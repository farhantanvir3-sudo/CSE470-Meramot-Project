<?php

namespace App\Services;

use App\Http\Controllers\AdminLedgerController;
use App\Http\Controllers\ServicePackageController;
use App\Models\AuditLog;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Models\Voucher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * Payment Settlement Service (Week 4 Layered SoC + Week 8 Extract Class)
 * ============================================================================
 * Consolidates atomic `lockForUpdate()` payment settlement, invoice creation,
 * escrow hold/release, financial ledger posting, audit logging, and vendor
 * SMS Pro subscription activation shared by SSLCommerz and bKash gateways.
 * ============================================================================
 */
class PaymentSettlementService
{
    /**
     * Atomically settle a repair/spare-part online payment into PaymentTransaction,
     * Invoice, EscrowLedger, FinancialLedger, and AuditLog.
     *
     * @param  array<string, mixed>  $payload
     */
    public function settleRepairOrderPayment(
        PaymentTransaction $payment,
        array $payload,
        ?MultiChannelNotificationService $notifier = null,
        bool &$wasAlreadyPaid = false
    ): Invoice {
        $wasAlreadyPaid = false;

        $invoice = DB::transaction(function () use ($payment, $payload, &$wasAlreadyPaid): Invoice {
            $lockedPayment = PaymentTransaction::with([
                'repairRequest.customer',
                'repairRequest.repairJob.shop.vendorProfile',
                'invoice',
            ])->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status === 'PAID' && $lockedPayment->invoice) {
                $wasAlreadyPaid = true;
                return $lockedPayment->invoice;
            }

            $now = now();
            $req = $lockedPayment->repairRequest;
            $job = $req?->repairJob;
            $selectedChannel = strtoupper((string) ($payload['channel'] ?? $payload['card_type'] ?? $lockedPayment->payment_method ?? 'SSLCOMMERZ'));
            $dbMethod = in_array($selectedChannel, ['BKASH', 'NAGAD', 'CARD', 'CASH', 'SSLCOMMERZ'], true)
                ? $selectedChannel
                : 'SSLCOMMERZ';

            $shopId = $lockedPayment->invoice?->shop_id
                ?? $job?->shop_id
                ?? $req?->requested_shop_id
                ?? $req?->bids?->firstWhere('id', $req->selected_bid_id)?->shop_id;

            $invoice = $this->resolveOrCreatePaidInvoice($lockedPayment, $req, $job, $shopId, $now);

            $payerPhone = !empty($payload['payer_phone']) ? trim((string) $payload['payer_phone']) : null;
            $payerSuffix = $payerPhone ? " • bKash {$payerPhone}" : '';
            $gatewayMeta = $this->buildGatewayResponseMeta($payload, $selectedChannel, $payerPhone, $now);

            $lockedPayment->update([
                'invoice_id' => $invoice->id,
                'payment_method' => $dbMethod,
                'status' => 'PAID',
                'payer_phone' => $payerPhone ?: $lockedPayment->payer_phone,
                'paid_at' => $lockedPayment->paid_at ?? $now,
                'gateway_response' => json_encode($gatewayMeta),
            ]);

            if ($req) {
                $this->voidStalePendingTransactions($req->id, $lockedPayment->id, $now);
                $this->syncRepairRequestAndOrderMethod($req, $dbMethod);
            }

            $this->postEscrowAndFinancialLedgers(
                $lockedPayment,
                $invoice,
                $req,
                $job,
                $shopId,
                $selectedChannel,
                $payerSuffix,
                $now
            );

            $auditPayloadAfter = [
                'status' => 'PAID',
                'channel' => $selectedChannel,
                'amount' => (float) $lockedPayment->amount,
                'invoice_number' => $invoice->invoice_number,
            ];
            if ($payerPhone !== null) {
                $auditPayloadAfter['payer_phone'] = $payerPhone;
            }

            AuditLog::create([
                'actor_id' => auth()->id() ?? $lockedPayment->user_id,
                'action' => 'online_escrow_payment_authorized',
                'target_resource' => "payment_transactions:{$lockedPayment->id}",
                'payload_before' => ['status' => 'PENDING'],
                'payload_after' => $auditPayloadAfter,
                'ip_address' => request()->ip() ?? '127.0.0.1',
            ]);

            return $invoice;
        });

        $payment->refresh();

        if (!$wasAlreadyPaid && $payment->repairRequest?->customer) {
            $this->sendCustomerPaymentConfirmation(
                $payment,
                $invoice,
                $notifier ?? app(MultiChannelNotificationService::class)
            );
        }

        return $invoice;
    }

    /**
     * Atomically settle a vendor SMS Lead Pro bKash subscription payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array{already_settled: bool, payment: PaymentTransaction, expires_at: Carbon|null}
     */
    public function settleVendorSmsProSubscription(PaymentTransaction $payment, array $payload): array
    {
        $alreadySettled = false;
        $expiresAt = null;

        DB::transaction(function () use ($payment, $payload, &$alreadySettled, &$expiresAt): void {
            $lockedPayment = PaymentTransaction::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->status === 'PAID') {
                $alreadySettled = true;
                return;
            }

            $meta = json_decode((string) $lockedPayment->gateway_response, true) ?: [];
            $vp = VendorProfile::with('shops')->findOrFail($meta['vendor_profile_id']);
            $now = now();
            $baseStart = ($vp->sms_lead_subscription_expires_at && $vp->sms_lead_subscription_expires_at->isFuture())
                ? $vp->sms_lead_subscription_expires_at->copy()
                : $now->copy();
            $expiresAt = $baseStart->copy()->addDays(VendorSubscriptionRequest::DEFAULT_DURATION_DAYS);

            $trxId = (string) ($payload['bkash_trx_id'] ?? ('BK' . strtoupper(Str::random(8))));
            $paymentId = (string) ($payload['bkash_payment_id'] ?? ('TR0011' . strtoupper(Str::random(8))));
            $masked = (string) ($payload['wallet_masked'] ?? '');
            $phone = (string) ($payload['payer_phone'] ?? '');

            $lockedPayment->update([
                'payment_method' => 'BKASH',
                'status' => 'PAID',
                'payer_phone' => $phone ?: $lockedPayment->payer_phone,
                'paid_at' => $now,
                'gateway_response' => json_encode(array_merge($meta, [
                    'purpose' => 'vendor_sms_pro',
                    'vendor_profile_id' => $vp->id,
                    'mode' => $payload['gateway_mode'] ?? 'bkash_tokenized_checkout',
                    'channel' => 'BKASH',
                    'statusCode' => $payload['statusCode'] ?? '0000',
                    'statusMessage' => $payload['statusMessage'] ?? 'Successful',
                    'bkash_trx_id' => $trxId,
                    'bkash_payment_id' => $paymentId,
                    'wallet_masked' => $masked,
                    'payer_phone' => $phone,
                    'authorized_at' => $now->toIso8601String(),
                ])),
            ]);

            VendorSubscriptionRequest::create([
                'vendor_profile_id' => $vp->id,
                'plan_code' => VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY,
                'amount_bdt' => (float) $lockedPayment->amount,
                'duration_days' => VendorSubscriptionRequest::DEFAULT_DURATION_DAYS,
                'payment_channel' => 'BKASH_GATEWAY',
                'merchant_number' => VendorSubscriptionRequest::MERCHANT_BKASH_NUMBER,
                'sender_phone' => $phone,
                'transaction_id' => $trxId,
                'status' => VendorSubscriptionRequest::STATUS_APPROVED,
                'starts_at' => $now,
                'expires_at' => $expiresAt,
                'reviewed_at' => $now,
                'admin_note' => "Auto-approved via bKash Tokenized Checkout ({$paymentId}).",
            ]);

            $vp->update([
                'sms_lead_subscription_expires_at' => $expiresAt,
                'sms_lead_plan_code' => VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY,
                'notify_sms_enabled' => true,
            ]);

            AdminLedgerController::logEntry(
                'PLATFORM_COMMISSION',
                'CREDIT',
                (float) $lockedPayment->amount,
                "Vendor SMS Lead Pro subscription via bKash ({$trxId}) • bKash {$phone}",
                [
                    'shop_id' => $vp->shops->first()?->id,
                    'payment_id' => (int) $lockedPayment->id,
                ]
            );

            AuditLog::create([
                'actor_id' => auth()->id() ?? $lockedPayment->user_id,
                'action' => 'vendor_sms_pro_bkash_activated',
                'target_resource' => "payment_transactions:{$lockedPayment->id}",
                'payload_before' => ['status' => 'PENDING'],
                'payload_after' => [
                    'status' => 'PAID',
                    'channel' => 'BKASH',
                    'amount' => (float) $lockedPayment->amount,
                    'bkash_trx_id' => $trxId,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
                'ip_address' => request()->ip() ?? '127.0.0.1',
            ]);
        });

        $payment->refresh();

        return [
            'already_settled' => $alreadySettled,
            'payment' => $payment,
            'expires_at' => $expiresAt,
        ];
    }

    private function resolveOrCreatePaidInvoice(
        PaymentTransaction $lockedPayment,
        ?RepairRequest $req,
        $job,
        ?int $shopId,
        Carbon $now
    ): Invoice {
        $invoice = $lockedPayment->invoice;
        if ($invoice) {
            $invoice->update([
                'status' => 'PAID',
                'shop_id' => $invoice->shop_id ?? $shopId,
                'repair_job_id' => $invoice->repair_job_id ?? $job?->id,
                'paid_at' => $invoice->paid_at ?? $now,
            ]);

            return $invoice;
        }

        $breakdown = $req ? OrderPricingEngine::forRepairRequest($req) : [
            'invoice_subtotal' => (float) $lockedPayment->amount,
            'escrow_fee' => 0.0,
            'delivery_fee' => 0.0,
            'discount_amount' => 0.0,
            'total_payable' => (float) $lockedPayment->amount,
            'line_items' => [[
                'shop_service_id' => null,
                'title' => $req?->title ?: 'Repair Payment',
                'description' => 'Verified workshop service & hardware listing',
                'quantity' => 1,
                'unit_price' => (float) $lockedPayment->amount,
                'total_price' => (float) $lockedPayment->amount,
            ]],
        ];

        $invoice = Invoice::create([
            'repair_request_id' => $req?->id,
            'repair_job_id' => $job?->id,
            'shop_id' => $shopId,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-' . $now->format('Y') . '-' . str_pad((string) ($req?->id ?? $lockedPayment->id), 4, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3)),
            'subtotal_amount' => $breakdown['invoice_subtotal'],
            'delivery_amount' => $breakdown['delivery_fee'],
            'discount_amount' => $breakdown['discount_amount'],
            'commission_amount' => round((float) ($breakdown['escrow_fee'] ?? 0), 2),
            'total_amount' => $breakdown['total_payable'],
            'issued_at' => $now,
            'due_at' => $now,
            'paid_at' => $now,
        ]);

        foreach ($breakdown['line_items'] as $li) {
            $invoice->lineItems()->create($li);
        }

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildGatewayResponseMeta(
        array $payload,
        string $selectedChannel,
        ?string $payerPhone,
        Carbon $now
    ): array {
        $meta = [
            'mode' => $payload['gateway_mode'] ?? 'meramot_sandbox_escrow',
            'channel' => $selectedChannel,
            'wallet_masked' => $payload['wallet_masked'] ?? '017****0000',
            'payer_phone' => $payerPhone,
            'val_id' => (string) ($payload['val_id'] ?? ('SBX-VAL-' . strtoupper(Str::random(8)))),
            'bank_tran_id' => (string) ($payload['bank_tran_id'] ?? ('SBX-BNK-' . strtoupper(Str::random(8)))),
            'authorized_at' => $now->toIso8601String(),
        ];

        foreach (['purpose', 'bkash_trx_id', 'bkash_payment_id', 'statusCode', 'statusMessage'] as $extraKey) {
            if (array_key_exists($extraKey, $payload)) {
                $meta[$extraKey] = $payload[$extraKey];
            }
        }

        return $meta;
    }

    private function voidStalePendingTransactions(int $repairRequestId, int $activePaymentId, Carbon $now): void
    {
        $stalePending = PaymentTransaction::where('repair_request_id', $repairRequestId)
            ->where('id', '!=', $activePaymentId)
            ->where('status', 'PENDING')
            ->get();

        foreach ($stalePending as $staleTxn) {
            $staleMeta = json_decode((string) $staleTxn->gateway_response, true);
            if (!is_array($staleMeta)) {
                $staleMeta = $staleTxn->gateway_response ? ['raw_gateway_response' => (string) $staleTxn->gateway_response] : [];
            }
            $staleMeta['void_reason'] = 'Superseded by completed online payment';
            $staleMeta['superseded_by_payment_id'] = $activePaymentId;
            $staleMeta['superseded_at'] = $now->toIso8601String();
            $staleTxn->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode($staleMeta),
            ]);
        }
    }

    private function syncRepairRequestAndOrderMethod(RepairRequest $req, string $dbMethod): void
    {
        $reqUpdates = ['payment_method' => $dbMethod];
        if (is_string($req->description) && preg_match('/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i', $req->description)) {
            $syncedDescription = preg_replace(
                '/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i',
                'Payment: ' . $dbMethod,
                $req->description
            );
            if (is_string($syncedDescription) && $syncedDescription !== $req->description) {
                $reqUpdates['description'] = $syncedDescription;
            }
        }

        $req->update($reqUpdates);
        Order::syncFromRepairRequest($req->fresh(), ['payment_method' => $dbMethod]);
    }

    private function postEscrowAndFinancialLedgers(
        PaymentTransaction $lockedPayment,
        Invoice $invoice,
        ?RepairRequest $req,
        $job,
        ?int $shopId,
        string $selectedChannel,
        string $payerSuffix,
        Carbon $now
    ): void {
        $vendorNet = round((float) $invoice->subtotal_amount, 2);
        $shopForRate = $job?->shop ?? ($shopId ? RepairShop::with('vendorProfile')->find($shopId) : null);
        $rateDecimal = ServicePackageController::resolveCommissionRatePct($shopForRate) / 100.0;
        $commission = (float) $invoice->commission_amount > 0
            ? round((float) $invoice->commission_amount, 2)
            : round($vendorNet * $rateDecimal, 2);
        $effectiveRateDecimal = $vendorNet > 0 ? ($commission / $vendorNet) : $rateDecimal;
        $subtotalGross = round($vendorNet + $commission, 2);
        $vendorUserId = $job?->shop?->vendorProfile?->user_id
            ?? $invoice->shop?->vendorProfile?->user_id;

        $hasHold = DB::table('escrow_ledgers')
            ->where('payment_id', $lockedPayment->id)
            ->where('action', 'HOLD')
            ->exists();

        if (!$hasHold) {
            DB::table('escrow_ledgers')->insert([
                'payment_id' => $lockedPayment->id,
                'repair_request_id' => $req?->id,
                'customer_user_id' => $lockedPayment->user_id,
                'vendor_user_id' => $vendorUserId,
                'amount' => (float) $lockedPayment->amount,
                'gross_amount' => $subtotalGross,
                'platform_commission_amount' => $commission,
                'vendor_net_amount' => $vendorNet,
                'action' => 'HOLD',
                'note' => "Online {$selectedChannel} payment secured in Meramot Escrow ({$lockedPayment->transaction_reference})",
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $isJobAlreadyCompleted = ($req?->status === 'COMPLETED') || ($job?->status === 'COMPLETED');
        $hasCustomerLedger = FinancialLedger::where('payment_id', $lockedPayment->id)
            ->where('entry_type', 'CUSTOMER_PAYMENT')
            ->exists();

        if (!$hasCustomerLedger) {
            if ($isJobAlreadyCompleted && $shopId) {
                AdminLedgerController::settleOrderWithCommission(
                    $vendorNet,
                    (int) $shopId,
                    (int) $lockedPayment->id,
                    (int) $invoice->id,
                    $effectiveRateDecimal,
                    "Online {$selectedChannel} settlement ({$lockedPayment->transaction_reference}){$payerSuffix}"
                );
            } else {
                AdminLedgerController::logEntry(
                    'CUSTOMER_PAYMENT',
                    'CREDIT',
                    $subtotalGross,
                    "Online {$selectedChannel} escrow inflow received (Vendor ৳{$vendorNet} + Fee ৳{$commission}) ({$lockedPayment->transaction_reference}){$payerSuffix}",
                    [
                        'shop_id' => $shopId ? (int) $shopId : null,
                        'payment_id' => (int) $lockedPayment->id,
                        'invoice_id' => (int) $invoice->id,
                    ]
                );
            }

            $this->postDeliveryLogisticsLedger($lockedPayment, $invoice, $req, $shopId, $selectedChannel, $payerSuffix);
        }

        if ($isJobAlreadyCompleted) {
            $hasRelease = DB::table('escrow_ledgers')
                ->where('payment_id', $lockedPayment->id)
                ->where('action', 'RELEASE')
                ->exists();

            if (!$hasRelease) {
                DB::table('escrow_ledgers')->insert([
                    'payment_id' => $lockedPayment->id,
                    'repair_request_id' => $req?->id,
                    'customer_user_id' => $lockedPayment->user_id,
                    'vendor_user_id' => $vendorUserId,
                    'amount' => (float) $lockedPayment->amount,
                    'gross_amount' => $subtotalGross,
                    'platform_commission_amount' => $commission,
                    'vendor_net_amount' => $vendorNet,
                    'action' => 'RELEASE',
                    'note' => "Escrow released for completed Repair Request #{$req?->id}",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    private function postDeliveryLogisticsLedger(
        PaymentTransaction $lockedPayment,
        Invoice $invoice,
        ?RepairRequest $req,
        ?int $shopId,
        string $selectedChannel,
        string $payerSuffix
    ): void {
        $deliveryAmt = round((float) ($invoice->delivery_amount ?? 0), 2);
        $voucherCodeUpper = strtoupper((string) ($req?->voucher_code ?? ''));
        $isFreeCourierVoucher = in_array($voucherCodeUpper, ['FREEDELIVERY', 'SHOPFREE', 'FREECOURIER'], true);

        if (!$isFreeCourierVoucher && $voucherCodeUpper !== '' && Schema::hasTable('vouchers')) {
            $vRow = $req?->voucher_id
                ? Voucher::find($req->voucher_id)
                : Voucher::where('code', $voucherCodeUpper)->first();
            $isFreeCourierVoucher = $vRow && $vRow->discount_type === Voucher::DISCOUNT_FREE_COURIER;
        }

        $deliveryDiscounted = $isFreeCourierVoucher
            ? min($deliveryAmt, (float) ($invoice->discount_amount ?? 0))
            : 0.0;
        $netLogisticsInflow = max(0.0, round($deliveryAmt - $deliveryDiscounted, 2));

        if ($netLogisticsInflow > 0.009) {
            AdminLedgerController::logEntry(
                'DELIVERY_FEE',
                'CREDIT',
                $netLogisticsInflow,
                "Platform pickup & delivery logistics fee collected via {$selectedChannel} ({$lockedPayment->transaction_reference}){$payerSuffix}",
                [
                    'shop_id' => $shopId ? (int) $shopId : null,
                    'payment_id' => (int) $lockedPayment->id,
                    'invoice_id' => (int) $invoice->id,
                ]
            );
        }
    }

    private function sendCustomerPaymentConfirmation(
        PaymentTransaction $payment,
        Invoice $invoice,
        MultiChannelNotificationService $notifier
    ): void {
        try {
            $reqForCopy = $payment->repairRequest;
            if (!$reqForCopy || !$reqForCopy->customer) {
                return;
            }
            $isPurePart = OrderWorkflowResolver::isPureSparePart($reqForCopy);
            $protectionHoldMsg = $isPurePart
                ? ($reqForCopy->hasReturnCourierLeg()
                    ? 'until your spare parts are delivered.'
                    : 'until you collect your spare parts at the store.')
                : 'until your repair is complete.';

            $notifier->notifyUser(
                user: $reqForCopy->customer,
                eventType: 'PAYMENT_CONFIRMED',
                title: "Payment Confirmed ({$invoice->invoice_number})",
                message: 'Your payment of BDT ' . number_format((float) $payment->amount, 2) . " ({$payment->transaction_reference}) is held safely by Meramot {$protectionHoldMsg}",
                actionUrl: "/invoices/{$invoice->id}",
                repairRequestId: $payment->repair_request_id,
                severity: 'success',
                sendEmail: true,
                sendSms: true
            );
        } catch (\Throwable $e) {
            // Non-blocking notification dispatch
        }
    }
}
