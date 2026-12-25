<?php

namespace App\Services;

use App\Http\Controllers\AdminLedgerController;
use App\Http\Controllers\ServicePackageController;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\ShopService;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * CSE470 Week 4 (Layered SoC) & Week 8 (Move Method + Extract Class):
 * Owns idempotent end-to-end completion settlement (Invoice, Line Items,
 * Warranties, Escrow HOLD/RELEASE, Counter-Cash/COD offset, and Double-Entry
 * FinancialLedger allocation) extracted from VendorBranchController.
 */
class JobSettlementService
{
    public function settleCompletedJob(RepairJob $job): void
    {
        $job->loadMissing(['repairRequest.requestedShop.vendorProfile', 'shop.vendorProfile', 'acceptedBid']);
        if (!$job->repairRequest) {
            return;
        }

        $pricing = OrderPricingEngine::forRepairRequest($job->repairRequest);
        $vendorNet = round((float) $pricing['items_subtotal'], 2);
        if ($vendorNet <= 0) {
            return;
        }

        $now = now();
        $ratePct = (float) ($pricing['platform_fee_rate_pct'] ?? ServicePackageController::resolveCommissionRatePct($job->shop));
        $rateDecimal = $ratePct / 100.0;
        $commission = round((float) $pricing['platform_fee'], 2);

        [$invoiceId, $vendorNet, $commission, $deliveryAmt] = $this->upsertFinalInvoice($job, $pricing, $vendorNet, $commission, $rateDecimal, $now);

        if (!$job->repairRequest->isPureSparePartOrder()) {
            $this->upsertRepairWarranty($job, $now);
        }

        app(WarrantyLifecycleService::class)->issueOrderWarrantiesForCompletedJob($job);

        $paidOnlineTxn = PaymentTransaction::where('repair_request_id', $job->repairRequest->id)
            ->where('status', 'PAID')
            ->where('payment_method', '!=', 'CASH')
            ->orderByDesc('id')
            ->first();

        $reqDisc = round(max(0.0, (float) ($pricing['discount_amount'] ?? $job->repairRequest->discount_amount ?? 0)), 2);
        $totalPayable = max(0.0, round($vendorNet + $commission + $deliveryAmt - $reqDisc, 2));
        $netLogisticsInflow = $this->computeNetLogisticsInflow($job, $deliveryAmt, $reqDisc);
        $effectiveRateDecimal = $vendorNet > 0 ? ($commission / $vendorNet) : $rateDecimal;
        $displayPct = rtrim(rtrim(number_format($effectiveRateDecimal * 100, 2), '0'), '.');

        if ($paidOnlineTxn) {
            $this->releaseEscrowAndNotify(
                $job,
                $paidOnlineTxn,
                $invoiceId,
                $vendorNet,
                $commission,
                $effectiveRateDecimal,
                $netLogisticsInflow,
                $displayPct,
                $now
            );
            return;
        }

        $this->settleCashOrCodJob(
            $job,
            $invoiceId,
            $vendorNet,
            $commission,
            $totalPayable,
            $effectiveRateDecimal,
            $netLogisticsInflow,
            $displayPct,
            $now
        );
    }

    public function releaseEscrowAndNotify(
        RepairJob $job,
        PaymentTransaction $payment,
        int $invoiceId,
        float $vendorNet,
        float $commission,
        float $effectiveRateDecimal,
        float $netLogisticsInflow,
        string $displayPct,
        Carbon $now
    ): void {
        if (!$payment->invoice_id) {
            $payment->update(['invoice_id' => $invoiceId]);
        }

        $this->ensureEscrowHoldAndRelease($job, $payment, $vendorNet, $commission, $now);

        $hasCustomerPayment = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'CUSTOMER_PAYMENT')
            ->exists();
        $hasVendorEarning = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'VENDOR_EARNING')
            ->exists();

        if (!$hasCustomerPayment) {
            $this->postFullOnlineLedgerSettlement($job, $payment, $invoiceId, $vendorNet, $effectiveRateDecimal, $netLogisticsInflow);
        } elseif (!$hasVendorEarning) {
            $this->postMissingCommissionAndEarning($job, $payment, $invoiceId, $vendorNet, $commission, $displayPct);
        }

        if (!$hasCustomerPayment || !$hasVendorEarning) {
            $this->notifyAdminsLedgerSettled($job, $vendorNet, $commission, $netLogisticsInflow);
        }
    }

    public function settleCashOrCodJob(
        RepairJob $job,
        int $invoiceId,
        float $vendorNet,
        float $commission,
        float $totalPayable,
        float $effectiveRateDecimal,
        float $netLogisticsInflow,
        string $displayPct,
        Carbon $now
    ): void {
        $resolvedMethod = $job->repairRequest->resolvedPaymentMethod();
        $paidCashTxn = PaymentTransaction::where('repair_request_id', $job->repairRequest->id)
            ->where('payment_method', 'CASH')
            ->orderByRaw("CASE WHEN status = 'PAID' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->first();

        if ($resolvedMethod !== 'CASH' && !$paidCashTxn) {
            DB::table('invoices')->where('id', $invoiceId)->update([
                'status' => 'ISSUED',
                'paid_at' => null,
                'updated_at' => $now,
            ]);
            return;
        }

        $payment = $this->upsertPaidCashTransaction($job, $paidCashTxn, $invoiceId, $totalPayable, $now);

        if (!$job->repairRequest->hasReturnCourierLeg()) {
            $this->recordCodCommissionOffset($job, $payment, $invoiceId, $vendorNet, $commission, $effectiveRateDecimal, $displayPct);
            return;
        }

        if ($this->hasUnremittedCodDelivery($job)) {
            return;
        }

        $hasCustomerPayment = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'CUSTOMER_PAYMENT')
            ->exists();
        if (!$hasCustomerPayment) {
            $this->postFullOnlineLedgerSettlement($job, $payment, $invoiceId, $vendorNet, $effectiveRateDecimal, $netLogisticsInflow);
            $this->notifyAdminsLedgerSettled($job, $vendorNet, $commission, $netLogisticsInflow);
        }
    }

    public function recordCodCommissionOffset(
        RepairJob $job,
        PaymentTransaction $payment,
        int $invoiceId,
        float $vendorNet,
        float $commission,
        float $effectiveRateDecimal,
        string $displayPct
    ): void {
        $alreadyCommissionPosted = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'PLATFORM_COMMISSION')
            ->exists();
        if ($alreadyCommissionPosted) {
            return;
        }

        NotificationHubService::withoutAutoLedgerNotifications(function () use ($vendorNet, $commission, $displayPct, $job, $payment, $invoiceId, $effectiveRateDecimal) {
            if (method_exists(AdminLedgerController::class, 'settleCounterCashCommission')) {
                AdminLedgerController::settleCounterCashCommission(
                    $vendorNet,
                    (int) $job->shop_id,
                    (int) $payment->id,
                    $invoiceId,
                    $effectiveRateDecimal,
                    "Counter Cash — Repair Job #{$job->id} ({$job->repairRequest->title})"
                );
            } else {
                AdminLedgerController::logEntry(
                    'PLATFORM_COMMISSION',
                    'CREDIT',
                    $commission,
                    "{$displayPct}% counter-cash platform fee receivable on vendor subtotal ৳{$vendorNet} — Note: Job #{$job->id} ({$job->repairRequest->title})",
                    ['shop_id' => (int) $job->shop_id, 'payment_id' => (int) $payment->id, 'invoice_id' => $invoiceId]
                );
            }
        });
    }

    private function upsertFinalInvoice(
        RepairJob $job,
        array $pricing,
        float $vendorNet,
        float $commission,
        float $rateDecimal,
        Carbon $now
    ): array {
        $existingInvoice = DB::table('invoices')
            ->where(function ($q) use ($job) {
                $q->where('repair_job_id', $job->id)
                    ->orWhere('repair_request_id', $job->repairRequest->id);
            })
            ->orderByDesc('id')
            ->first();

        $deliveryAmt = round((float) ($pricing['logistics_total'] ?? 0), 2);
        if (!$existingInvoice) {
            return $this->createNewFinalInvoice($job, $pricing, $vendorNet, $commission, $deliveryAmt, $now);
        }

        $invoiceId = (int) $existingInvoice->id;
        $existingLineSum = (float) DB::table('invoice_line_items')->where('invoice_id', $invoiceId)->sum('total_price');
        $deliveryAmt = (float) ($existingInvoice->delivery_amount ?? $deliveryAmt);
        $discountAmt = (float) ($existingInvoice->discount_amount ?? $pricing['discount_amount'] ?? 0);

        $effectiveSubtotal = ($existingLineSum > 0 && abs($existingLineSum - (float) $existingInvoice->subtotal_amount) <= 0.02 && $existingInvoice->status === 'PAID')
            ? round($existingLineSum, 2)
            : $vendorNet;
        $effectiveCommission = ($existingInvoice->status === 'PAID' && (float) $existingInvoice->commission_amount > 0)
            ? round((float) $existingInvoice->commission_amount, 2)
            : round($effectiveSubtotal * $rateDecimal, 2);

        DB::table('invoices')->where('id', $invoiceId)->update([
            'repair_job_id' => $job->id,
            'shop_id' => $job->shop_id,
            'status' => 'PAID',
            'subtotal_amount' => $effectiveSubtotal,
            'commission_amount' => $effectiveCommission,
            'total_amount' => max(0.0, round($effectiveSubtotal + $effectiveCommission + $deliveryAmt - $discountAmt, 2)),
            'paid_at' => $existingInvoice->paid_at ?? $now,
            'updated_at' => $now,
        ]);

        if (abs($existingLineSum - $effectiveSubtotal) > 0.02) {
            DB::table('invoice_line_items')->where('invoice_id', $invoiceId)->delete();
            $primarySvcId = ShopService::where('shop_id', $job->shop_id)->value('id');
            DB::table('invoice_line_items')->insert([[
                'invoice_id' => $invoiceId,
                'shop_service_id' => $primarySvcId,
                'title' => $job->repairRequest->title,
                'description' => $job->diagnosis_notes ?: '100% Vendor workshop repair price (excl. platform fee & courier)',
                'quantity' => 1,
                'unit_price' => $effectiveSubtotal,
                'total_price' => $effectiveSubtotal,
                'created_at' => $now,
                'updated_at' => $now,
            ]]);
        }

        return [$invoiceId, $effectiveSubtotal, $effectiveCommission, $deliveryAmt];
    }

    private function createNewFinalInvoice(
        RepairJob $job,
        array $pricing,
        float $vendorNet,
        float $commission,
        float $deliveryAmt,
        Carbon $now
    ): array {
        $reqDiscountAmt = round((float) ($pricing['discount_amount'] ?? 0), 2);
        $invoiceId = DB::table('invoices')->insertGetId([
            'repair_request_id' => $job->repairRequest->id,
            'repair_job_id' => $job->id,
            'shop_id' => $job->shop_id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-' . $now->format('Y') . '-' . str_pad((string) $job->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3)),
            'subtotal_amount' => $vendorNet,
            'delivery_amount' => $deliveryAmt,
            'discount_amount' => $reqDiscountAmt,
            'commission_amount' => $commission,
            'total_amount' => max(0.0, round($vendorNet + $commission + $deliveryAmt - $reqDiscountAmt, 2)),
            'issued_at' => $now,
            'due_at' => $now,
            'paid_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('invoice_line_items')->insert($this->buildInitialInvoiceLines($job, $invoiceId, $vendorNet, $now));

        return [$invoiceId, $vendorNet, $commission, $deliveryAmt];
    }

    private function buildInitialInvoiceLines(RepairJob $job, int $invoiceId, float $gross, Carbon $now): array
    {
        $primarySvcId = ShopService::where('shop_id', $job->shop_id)->value('id');
        $invoiceLines = [];

        if (($job->repairRequest->source ?? 'MARKETPLACE') !== 'DIRECT_SERVICE') {
            $partsItems = $job->resolvedPartsItems();
            $partsSum = round((float) collect($partsItems)->sum('cost'), 2);
            $laborAmount = $job->resolvedLaborCost();

            if (!empty($partsItems) && abs(($partsSum + $laborAmount) - $gross) <= 0.02) {
                foreach ($partsItems as $part) {
                    $cost = round((float) $part['cost'], 2);
                    $partDays = (int) ($part['warranty_days'] ?? 0);
                    $partDesc = (!empty($part['has_warranty']) && $partDays > 0)
                        ? "Itemized replacement part • {$partDays}-day warranty included"
                        : 'Itemized replacement part • No extended part warranty';
                    $invoiceLines[] = [
                        'invoice_id' => $invoiceId,
                        'shop_service_id' => $primarySvcId,
                        'title' => $part['name'],
                        'description' => $partDesc,
                        'quantity' => 1,
                        'unit_price' => $cost,
                        'total_price' => $cost,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $remainingLabor = round($gross - $partsSum, 2);
                if ($remainingLabor > 0) {
                    $invoiceLines[] = [
                        'invoice_id' => $invoiceId,
                        'shop_service_id' => $primarySvcId,
                        'title' => 'Certified Technician Labor & Calibration',
                        'description' => $job->diagnosis_notes ?: 'Completed bench diagnostics & quality verification',
                        'quantity' => 1,
                        'unit_price' => $remainingLabor,
                        'total_price' => $remainingLabor,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        if (empty($invoiceLines)) {
            $invoiceLines[] = [
                'invoice_id' => $invoiceId,
                'shop_service_id' => $primarySvcId,
                'title' => $job->repairRequest->title,
                'description' => $job->diagnosis_notes ?: 'Completed workshop repair & quality calibration',
                'quantity' => 1,
                'unit_price' => $gross,
                'total_price' => $gross,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $invoiceLines;
    }

    private function upsertRepairWarranty(RepairJob $job, Carbon $now): void
    {
        $hasWarranty = $job->hasWarrantyCoverage();
        $warrantyDays = $hasWarranty ? $job->resolvedWarrantyDays() : 0;

        $warrantiedPartLabels = [];
        foreach ($job->resolvedPartsItems() as $part) {
            $partDays = (int) ($part['warranty_days'] ?? 0);
            if (!empty($part['has_warranty']) && $partDays > 0) {
                $warrantiedPartLabels[] = "{$part['name']} ({$partDays} days)";
            }
        }

        $warrantyDetails = $hasWarranty
            ? (!empty($warrantiedPartLabels)
                ? 'Covered parts: ' . implode(', ', $warrantiedPartLabels) . '.'
                : "Covers replaced hardware components and bench workmanship for {$warrantyDays} days from completion.")
            : 'Completed without extended parts warranty coverage per accepted workshop quote.';

        DB::table('warranties')->updateOrInsert(
            ['repair_job_id' => $job->id],
            [
                'title' => $hasWarranty
                    ? "{$warrantyDays}-Day Meramot Verified Repair Warranty"
                    : 'Standard Bench Sign-Off (No Extended Warranty)',
                'details' => $warrantyDetails,
                'duration_days' => $warrantyDays,
                'starts_at' => $now,
                'ends_at' => $now->copy()->addDays($warrantyDays),
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    private function computeNetLogisticsInflow(RepairJob $job, float $deliveryAmt, float $reqDisc): float
    {
        $voucherCodeUpper = strtoupper((string) ($job->repairRequest->voucher_code ?? ''));
        $isFreeCourierVoucher = in_array($voucherCodeUpper, ['FREEDELIVERY', 'SHOPFREE', 'FREECOURIER'], true);

        if (!$isFreeCourierVoucher && $voucherCodeUpper !== '' && Schema::hasTable('vouchers')) {
            $vRow = $job->repairRequest->voucher_id
                ? Voucher::find($job->repairRequest->voucher_id)
                : Voucher::where('code', $voucherCodeUpper)->first();
            $isFreeCourierVoucher = $vRow && $vRow->discount_type === Voucher::DISCOUNT_FREE_COURIER;
        }

        $deliveryDiscounted = $isFreeCourierVoucher ? min($deliveryAmt, $reqDisc) : 0.0;
        return max(0.0, round($deliveryAmt - $deliveryDiscounted, 2));
    }

    private function ensureEscrowHoldAndRelease(
        RepairJob $job,
        PaymentTransaction $payment,
        float $vendorNet,
        float $commission,
        Carbon $now
    ): void {
        $vendorUserId = $job->shop?->vendorProfile?->user_id;
        $hasEscrowHold = DB::table('escrow_ledgers')->where('payment_id', $payment->id)->where('action', 'HOLD')->exists();
        $hasEscrowRelease = DB::table('escrow_ledgers')->where('payment_id', $payment->id)->where('action', 'RELEASE')->exists();

        $baseRow = [
            'payment_id' => $payment->id,
            'repair_request_id' => $job->repairRequest->id,
            'customer_user_id' => $job->repairRequest->customer_id,
            'vendor_user_id' => $vendorUserId,
            'amount' => (float) $payment->amount,
            'gross_amount' => round($vendorNet + $commission, 2),
            'platform_commission_amount' => $commission,
            'vendor_net_amount' => $vendorNet,
        ];

        if (!$hasEscrowHold) {
            DB::table('escrow_ledgers')->insert(array_merge($baseRow, [
                'action' => 'HOLD',
                'note' => "Escrow hold captured for Repair Job #{$job->id}",
                'created_at' => $job->started_at ?? $now,
                'updated_at' => $job->started_at ?? $now,
            ]));
        }

        if (!$hasEscrowRelease) {
            DB::table('escrow_ledgers')->insert(array_merge($baseRow, [
                'action' => 'RELEASE',
                'note' => "Escrow released upon completion of Repair Job #{$job->id}",
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }

    private function postFullOnlineLedgerSettlement(
        RepairJob $job,
        PaymentTransaction $payment,
        int $invoiceId,
        float $vendorNet,
        float $effectiveRateDecimal,
        float $netLogisticsInflow
    ): void {
        NotificationHubService::withoutAutoLedgerNotifications(function () use ($vendorNet, $job, $payment, $invoiceId, $effectiveRateDecimal, $netLogisticsInflow) {
            AdminLedgerController::settleOrderWithCommission(
                $vendorNet,
                (int) $job->shop_id,
                (int) $payment->id,
                $invoiceId,
                $effectiveRateDecimal,
                "Repair Job #{$job->id} ({$job->repairRequest->title})"
            );

            if ($netLogisticsInflow > 0.009) {
                AdminLedgerController::logEntry(
                    'DELIVERY_FEE',
                    'CREDIT',
                    $netLogisticsInflow,
                    "Platform pickup & delivery logistics fee for Repair Job #{$job->id}",
                    ['shop_id' => (int) $job->shop_id, 'payment_id' => (int) $payment->id, 'invoice_id' => $invoiceId]
                );
            }
        });
    }

    private function postMissingCommissionAndEarning(
        RepairJob $job,
        PaymentTransaction $payment,
        int $invoiceId,
        float $vendorNet,
        float $commission,
        string $displayPct
    ): void {
        NotificationHubService::withoutAutoLedgerNotifications(function () use ($job, $commission, $vendorNet, $displayPct, $payment, $invoiceId) {
            $noteSuffix = " — Note: Repair Job #{$job->id} ({$job->repairRequest->title})";
            AdminLedgerController::logEntry(
                'PLATFORM_COMMISSION',
                'CREDIT',
                $commission,
                "{$displayPct}% platform fee on vendor earning ৳{$vendorNet} (excl. delivery){$noteSuffix}",
                ['shop_id' => (int) $job->shop_id, 'payment_id' => (int) $payment->id, 'invoice_id' => $invoiceId]
            );
            AdminLedgerController::logEntry(
                'VENDOR_EARNING',
                'DEBIT',
                $vendorNet,
                "100% vendor listed price allocated to workshop escrow (৳{$vendorNet}){$noteSuffix}",
                ['shop_id' => (int) $job->shop_id, 'payment_id' => (int) $payment->id, 'invoice_id' => $invoiceId]
            );
        });
    }

    private function upsertPaidCashTransaction(
        RepairJob $job,
        ?PaymentTransaction $paidCashTxn,
        int $invoiceId,
        float $totalPayable,
        Carbon $now
    ): PaymentTransaction {
        if (!$paidCashTxn) {
            return PaymentTransaction::create([
                'repair_request_id' => $job->repairRequest->id,
                'user_id' => $job->repairRequest->customer_id,
                'invoice_id' => $invoiceId,
                'amount' => $totalPayable,
                'currency' => 'BDT',
                'payment_method' => 'CASH',
                'status' => 'PAID',
                'paid_at' => $now,
                'transaction_reference' => 'MRM-JOB-' . $job->id . '-' . strtoupper(Str::random(4)),
            ]);
        }

        $paidCashTxn->update([
            'invoice_id' => $invoiceId,
            'status' => 'PAID',
            'paid_at' => $paidCashTxn->paid_at ?? $now,
            'amount' => $totalPayable,
        ]);

        return $paidCashTxn;
    }

    private function hasUnremittedCodDelivery(RepairJob $job): bool
    {
        if (!Schema::hasColumn('delivery_jobs', 'is_cod') || !Schema::hasColumn('delivery_jobs', 'cod_remitted_at')) {
            return false;
        }
        return DeliveryJob::where('repair_request_id', $job->repairRequest->id)
            ->where('is_cod', true)
            ->whereNull('cod_remitted_at')
            ->exists();
    }

    private function notifyAdminsLedgerSettled(RepairJob $job, float $vendorNet, float $commission, float $netLogisticsInflow): void
    {
        if (!app()->runningInConsole() || app()->runningUnitTests()) {
            app(NotificationHubService::class)->notifyAdmins(
                sourceKey: 'ledger_changes',
                type: 'LEDGER_SETTLEMENT',
                title: "Ledger Settled: Job #{$job->id}",
                message: "Recorded ৳" . number_format($vendorNet + $commission + $netLogisticsInflow, 2) . " settlement (Fee ৳" . number_format($commission, 2) . ") for " . ($job->shop?->name ?? "Shop #{$job->shop_id}") . '.',
                actionUrl: '/admin/financial-overview'
            );
        }
    }
}
