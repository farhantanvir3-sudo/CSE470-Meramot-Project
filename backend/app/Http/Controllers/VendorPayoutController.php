<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FinancialLedger;
use App\Models\RepairShop;
use App\Models\RiderEarnings;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use App\Services\MultiChannelNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * FEATURE R18: Automated Vendor & Courier Payout & Net Commission Settlement
 * ============================================================================
 * Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
 * Sprint: Sprint 3
 * Architectural Layer: Controller (VendorPayoutController)
 * Models Touched: VendorPayout, FinancialLedger, VendorProfile, RiderEarnings, AuditLog
 * Views Rendered: admin/payouts/manage.blade.php, vendor/dashboard.blade.php (Payouts Tab)
 * ============================================================================
 */
class VendorPayoutController extends Controller
{
    /**
     * Compute deterministic 100% Vendor Net / Platform Fee escrow summary per shop ID in 4 batched queries.
     *
     * @param  int[]  $shopIds  Empty array computes summaries across all shops with ledger/payout activity.
     * @return array<int, array<string, float>>
     */
    public static function computeShopEscrowSummaryBatch(array $shopIds = []): array
    {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $shopIds), fn (int $id) => $id > 0)));

        $ledgerRows = FinancialLedger::query()
            ->whereNotNull('shop_id')
            ->when($normalizedIds !== [], fn ($q) => $q->whereIn('shop_id', $normalizedIds))
            ->whereIn('entry_type', ['CUSTOMER_PAYMENT', 'PLATFORM_COMMISSION', 'VENDOR_EARNING', 'VENDOR_PAYOUT'])
            ->select('shop_id', 'entry_type', 'direction', DB::raw('SUM(amount) as total_amount'))
            ->groupBy('shop_id', 'entry_type', 'direction')
            ->get();

        $codOwedByShop = FinancialLedger::query()
            ->whereNotNull('shop_id')
            ->when($normalizedIds !== [], fn ($q) => $q->whereIn('shop_id', $normalizedIds))
            ->where('entry_type', 'ADJUSTMENT')
            ->where('direction', 'DEBIT')
            ->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", ['%counter cash commission offset%'])
                  ->orWhereHas('payment', fn ($pq) => $pq->where('payment_method', 'CASH'));
            })
            ->select('shop_id', DB::raw('SUM(amount) as total_amount'))
            ->groupBy('shop_id')
            ->pluck('total_amount', 'shop_id');

        $pendingByShop = VendorPayout::query()
            ->whereNotNull('shop_id')
            ->when($normalizedIds !== [], fn ($q) => $q->whereIn('shop_id', $normalizedIds))
            ->where('status', 'PENDING')
            ->select('shop_id', DB::raw('SUM(amount) as total_amount'))
            ->groupBy('shop_id')
            ->pluck('total_amount', 'shop_id');

        $clawbacksByShop = AdminLedgerController::computeShopVendorClawbacks($normalizedIds);

        $ledgerGrouped = [];
        foreach ($ledgerRows as $row) {
            $sid = (int) $row->shop_id;
            $type = (string) $row->entry_type;
            $dir = strtoupper((string) $row->direction);
            $amt = (float) $row->total_amount;

            $ledgerGrouped[$sid][$type] = ($ledgerGrouped[$sid][$type] ?? 0.0) + $amt;
            $ledgerGrouped[$sid]["{$type}:{$dir}"] = ($ledgerGrouped[$sid]["{$type}:{$dir}"] ?? 0.0) + $amt;
        }

        $targetShopIds = $normalizedIds !== []
            ? $normalizedIds
            : array_values(array_unique(array_merge(
                array_keys($ledgerGrouped),
                array_map('intval', $codOwedByShop->keys()->all()),
                array_map('intval', $pendingByShop->keys()->all()),
                array_map('intval', array_keys($clawbacksByShop))
            )));

        $summaries = [];
        foreach ($targetShopIds as $sid) {
            $sLedger = $ledgerGrouped[$sid] ?? [];
            $grossInflow = (float) ($sLedger['CUSTOMER_PAYMENT'] ?? 0.0);
            $commissionCredit = (float) ($sLedger['PLATFORM_COMMISSION:CREDIT'] ?? 0.0);
            $commissionDebit = (float) ($sLedger['PLATFORM_COMMISSION:DEBIT'] ?? 0.0);
            $vendorAllocated = (float) ($sLedger['VENDOR_EARNING'] ?? 0.0);
            $paidOut = round((float) ($sLedger['VENDOR_PAYOUT'] ?? 0.0), 2);
            $refundClawback = (float) ($clawbacksByShop[$sid] ?? 0.0);

            $netAllocated = max(0.0, round($vendorAllocated - $refundClawback, 2));
            $pendingRequested = round((float) ($pendingByShop[$sid] ?? 0.0), 2);
            $codCommissionOwed = round((float) ($codOwedByShop[$sid] ?? 0.0), 2);
            $unsettledBalance = max(0.0, round($netAllocated - $paidOut - $codCommissionOwed, 2));
            $availableToRequest = max(0.0, round($unsettledBalance - $pendingRequested, 2));

            $summaries[$sid] = [
                'gross_inflow' => round($grossInflow, 2),
                'commission_deducted' => max(0.0, round($commissionCredit - $commissionDebit, 2)),
                'cod_commission_owed' => $codCommissionOwed,
                'net_allocated' => $netAllocated,
                'paid_out' => $paidOut,
                'pending_requested' => $pendingRequested,
                'unsettled_balance' => $unsettledBalance,
                'available_to_request' => $availableToRequest,
            ];
        }

        return $summaries;
    }

    /**
     * Compute deterministic 90% Vendor Net / 10% Platform Commission escrow summary for shop IDs.
     */
    public static function computeShopEscrowSummary(array $shopIds): array
    {
        if (empty($shopIds)) {
            return [
                'gross_inflow' => 0.0,
                'commission_deducted' => 0.0,
                'cod_commission_owed' => 0.0,
                'net_allocated' => 0.0,
                'paid_out' => 0.0,
                'pending_requested' => 0.0,
                'unsettled_balance' => 0.0,
                'available_to_request' => 0.0,
            ];
        }

        if (count($shopIds) === 1) {
            $sid = (int) reset($shopIds);
            return self::computeShopEscrowSummaryBatch([$sid])[$sid] ?? [
                'gross_inflow' => 0.0,
                'commission_deducted' => 0.0,
                'cod_commission_owed' => 0.0,
                'net_allocated' => 0.0,
                'paid_out' => 0.0,
                'pending_requested' => 0.0,
                'unsettled_balance' => 0.0,
                'available_to_request' => 0.0,
            ];
        }

        $ledgerRows = FinancialLedger::whereIn('shop_id', $shopIds)
            ->whereIn('entry_type', ['CUSTOMER_PAYMENT', 'PLATFORM_COMMISSION', 'VENDOR_EARNING', 'VENDOR_PAYOUT'])
            ->select('entry_type', 'direction', DB::raw('SUM(amount) as total_amount'))
            ->groupBy('entry_type', 'direction')
            ->get();

        $grossInflow = 0.0;
        $commissionCredit = 0.0;
        $commissionDebit = 0.0;
        $vendorAllocated = 0.0;
        $paidOutRaw = 0.0;

        foreach ($ledgerRows as $row) {
            $amt = (float) $row->total_amount;
            $dir = strtoupper((string) $row->direction);
            match ($row->entry_type) {
                'CUSTOMER_PAYMENT' => $grossInflow += $amt,
                'PLATFORM_COMMISSION' => $dir === 'DEBIT' ? ($commissionDebit += $amt) : ($commissionCredit += $amt),
                'VENDOR_EARNING' => $vendorAllocated += $amt,
                'VENDOR_PAYOUT' => $paidOutRaw += $amt,
                default => null,
            };
        }

        $refundClawback = AdminLedgerController::computeTotalVendorClawback($shopIds);

        $netAllocated = max(0.0, round($vendorAllocated - $refundClawback, 2));
        $paidOut = round($paidOutRaw, 2);

        $pendingRequested = round((float) VendorPayout::whereIn('shop_id', $shopIds)
            ->where('status', 'PENDING')
            ->sum('amount'), 2);

        $codCommissionOwed = round((float) FinancialLedger::whereIn('shop_id', $shopIds)
            ->where('entry_type', 'ADJUSTMENT')
            ->where('direction', 'DEBIT')
            ->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", ['%counter cash commission offset%'])
                  ->orWhereHas('payment', fn ($pq) => $pq->where('payment_method', 'CASH'));
            })
            ->sum('amount'), 2);

        $unsettledBalance = max(0.0, round($netAllocated - $paidOut - $codCommissionOwed, 2));
        $availableToRequest = max(0.0, round($unsettledBalance - $pendingRequested, 2));

        return [
            'gross_inflow' => round($grossInflow, 2),
            'commission_deducted' => max(0.0, round($commissionCredit - $commissionDebit, 2)),
            'cod_commission_owed' => $codCommissionOwed,
            'net_allocated' => $netAllocated,
            'paid_out' => $paidOut,
            'pending_requested' => $pendingRequested,
            'unsettled_balance' => $unsettledBalance,
            'available_to_request' => $availableToRequest,
        ];
    }

    /**
     * Display pending & historical vendor + rider payout settlements for Admin.
     * Route: GET /admin/payouts/manage
     */
    public function index(Request $request)
    {
        $statusFilter = strtoupper((string) $request->query('status', 'ALL'));
        $typeFilter = strtoupper((string) $request->query('recipient', 'ALL'));

        $colRecipient = trim((string) $request->query('col_recipient', ''));
        $colChannel = trim((string) $request->query('col_channel', ''));
        $colReference = trim((string) $request->query('col_reference', ''));
        $recipientTypes = array_values(array_filter(array_map(fn ($v) => strtoupper(trim((string) $v)), (array) $request->query('recipient_types', []))));
        $channels = array_values(array_filter(array_map(fn ($v) => strtoupper(trim((string) $v)), (array) $request->query('channels', []))));
        $statuses = array_values(array_filter(array_map(fn ($v) => strtoupper(trim((string) $v)), (array) $request->query('statuses', []))));

        if (in_array($statusFilter, ['PENDING', 'PAID', 'CANCELLED', 'FAILED'], true) && !in_array($statusFilter, $statuses, true)) {
            $statuses[] = $statusFilter;
        }
        if (in_array($typeFilter, ['VENDOR', 'RIDER'], true) && !in_array($typeFilter, $recipientTypes, true)) {
            $recipientTypes[] = $typeFilter;
        }

        $sortCol = (string) $request->query('sort_col', '');
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $payoutsQuery = VendorPayout::with([
            'shop.vendorProfile.user',
            'deliveryAgent.user',
            'processedByAdmin',
        ]);

        if ($statuses !== []) {
            $payoutsQuery->whereIn('status', $statuses);
        }

        if ($recipientTypes !== [] && count($recipientTypes) < 2) {
            if (in_array('VENDOR', $recipientTypes, true)) {
                $payoutsQuery->whereNotNull('shop_id');
            } elseif (in_array('RIDER', $recipientTypes, true)) {
                $payoutsQuery->whereNotNull('delivery_agent_id');
            }
        }

        if ($colRecipient !== '') {
            $recNeedle = '%' . strtolower($colRecipient) . '%';
            $payoutsQuery->where(function ($q) use ($recNeedle) {
                $q->whereHas('shop', fn ($sq) => $sq->whereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$recNeedle]))
                  ->orWhereHas('deliveryAgent.user', fn ($uq) => $uq->whereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$recNeedle]))
                  ->orWhereHas('deliveryAgent', fn ($dq) => $dq->whereRaw("LOWER(COALESCE(applicant_name, '')) LIKE ?", [$recNeedle]));
            });
        }

        if ($channels !== []) {
            $payoutsQuery->whereIn(DB::raw("UPPER(COALESCE(payout_method, 'BKASH'))"), $channels);
        }

        if ($colChannel !== '') {
            $chNeedle = '%' . strtolower($colChannel) . '%';
            $payoutsQuery->where(function ($q) use ($chNeedle) {
                $q->whereRaw("LOWER(COALESCE(payout_method, '')) LIKE ?", [$chNeedle])
                  ->orWhereRaw("LOWER(COALESCE(payout_account, '')) LIKE ?", [$chNeedle]);
            });
        }

        if ($colReference !== '') {
            $refNeedle = '%' . strtolower($colReference) . '%';
            $payoutsQuery->where(function ($q) use ($refNeedle) {
                $q->whereRaw("LOWER(COALESCE(reference_code, '')) LIKE ?", [$refNeedle])
                  ->orWhereRaw("LOWER(COALESCE(transaction_ref, '')) LIKE ?", [$refNeedle]);
            });
        }

        if ($sortCol === 'amount') {
            $payoutsQuery->orderBy('amount', $sortDir);
        } elseif ($sortCol === 'status') {
            $payoutsQuery->orderBy('status', $sortDir);
        } elseif ($sortCol === 'channel') {
            $payoutsQuery->orderBy('payout_method', $sortDir);
        } elseif ($sortCol === 'reference') {
            $payoutsQuery->orderBy('reference_code', $sortDir);
        } else {
            $payoutsQuery->orderByRaw("CASE WHEN status = 'PENDING' THEN 0 ELSE 1 END");
        }

        $payouts = $payoutsQuery->orderByDesc('id')->paginate(20)->withQueryString();

        $distinctChannels = VendorPayout::whereNotNull('payout_method')
            ->where('payout_method', '!=', '')
            ->pluck('payout_method')
            ->map(fn ($m) => strtoupper(trim((string) $m)))
            ->filter()
            ->unique()
            ->sort()
            ->values();
        if ($distinctChannels->isEmpty()) {
            $distinctChannels = collect(['BKASH', 'NAGAD', 'BANK']);
        }

        $payoutFilterOptions = [
            'recipient_types' => [
                ['value' => 'VENDOR', 'label' => 'Workshop'],
                ['value' => 'RIDER', 'label' => 'Courier'],
            ],
            'channels' => $distinctChannels->map(fn ($m) => ['value' => $m, 'label' => $m])->all(),
            'statuses' => [
                ['value' => 'PENDING', 'label' => 'Pending'],
                ['value' => 'PAID', 'label' => 'Paid'],
                ['value' => 'CANCELLED', 'label' => 'Cancelled'],
                ['value' => 'FAILED', 'label' => 'Failed'],
            ],
        ];

        $activePayoutFilters = [
            'col_recipient' => $colRecipient,
            'col_channel' => $colChannel,
            'col_reference' => $colReference,
            'recipient_types' => $recipientTypes,
            'channels' => $channels,
            'statuses' => $statuses,
        ];

        // Eligible unsettled workshops for 1-click Admin direct settlement (batched GROUP BY shop_id)
        $escrowSummaries = self::computeShopEscrowSummaryBatch();
        $unsettledShopIds = array_keys(array_filter(
            $escrowSummaries,
            fn (array $s) => ($s['unsettled_balance'] ?? 0.0) > 0.009
        ));

        $shopsWithEscrow = empty($unsettledShopIds)
            ? collect()
            : RepairShop::with('vendorProfile.user')
                ->whereIn('id', $unsettledShopIds)
                ->orderBy('name')
                ->get()
                ->map(function (RepairShop $shop) use ($escrowSummaries) {
                    $shop->escrow_summary = $escrowSummaries[$shop->id];
                    return $shop;
                })
                ->values();

        $pendingStats = VendorPayout::where('status', 'PENDING')
            ->selectRaw('COUNT(*) as pending_count, COALESCE(SUM(amount), 0) as pending_amount')
            ->first();

        $payoutTotals = FinancialLedger::whereIn('entry_type', ['VENDOR_PAYOUT', 'DELIVERY_PAYOUT'])
            ->select('entry_type', DB::raw('COALESCE(SUM(amount), 0) as total_amount'))
            ->groupBy('entry_type')
            ->pluck('total_amount', 'entry_type');

        $kpis = [
            'pending_count' => (int) ($pendingStats->pending_count ?? 0),
            'pending_amount' => round((float) ($pendingStats->pending_amount ?? 0.0), 2),
            'unsettled_workshop_pool' => round((float) $shopsWithEscrow->sum(fn ($s) => $s->escrow_summary['unsettled_balance']), 2),
            'vendor_paid_total' => round((float) ($payoutTotals['VENDOR_PAYOUT'] ?? 0.0), 2),
            'rider_paid_total' => round((float) ($payoutTotals['DELIVERY_PAYOUT'] ?? 0.0), 2),
        ];

        return view('admin.payouts.manage', compact(
            'payouts',
            'shopsWithEscrow',
            'kpis',
            'statusFilter',
            'typeFilter',
            'payoutFilterOptions',
            'activePayoutFilters'
        ));
    }

    /**
     * Disburse or reject a queued vendor / courier payout request.
     * Enforces FinancialLedger(VENDOR_PAYOUT).vendor_payout_id != null invariant.
     * Route: POST /admin/payouts/{id}/disburse
     */
    public function disbursePayout(Request $request, $id, MultiChannelNotificationService $notifier)
    {
        $payout = VendorPayout::with(['shop.vendorProfile.user', 'deliveryAgent.user'])->find($id);

        if (!$payout) {
            return redirect('/admin/payouts/manage')
                ->with('warning', "Payout request #{$id} could not be found.");
        }

        if ($payout->status === 'PAID') {
            return redirect('/admin/payouts/manage')
                ->with('warning', "Payout {$payout->reference_code} has already been disbursed.");
        }

        $decision = strtolower((string) $request->input('decision', 'disburse'));
        $adminNote = trim((string) $request->input('notes', ''));
        $txnRef = trim((string) ($request->input('transaction_ref') ?: ('SBX-DISB-' . strtoupper(Str::random(8)))));

        if (in_array($decision, ['reject', 'cancel'], true)) {
            DB::transaction(function () use ($payout, $adminNote) {
                $payout->update([
                    'status' => 'CANCELLED',
                    'processed_by_admin_id' => auth()->id(),
                    'notes' => $adminNote !== '' ? $adminNote : 'Cancelled by Meramot Treasury Admin.',
                ]);

                if ($payout->delivery_agent_id) {
                    RiderEarnings::where('delivery_agent_id', $payout->delivery_agent_id)
                        ->where('payout_status', 'requested')
                        ->when($payout->reference_code, fn ($q) => $q->where('payout_reference', $payout->reference_code))
                        ->update([
                            'payout_status' => 'unpaid',
                            'payout_reference' => null,
                        ]);
                }

                AuditLog::create([
                    'actor_id' => auth()->id(),
                    'action' => 'payout_request_cancelled',
                    'target_resource' => "vendor_payouts:{$payout->id}",
                    'payload_before' => ['status' => 'PENDING'],
                    'payload_after' => ['status' => 'CANCELLED', 'notes' => $adminNote],
                    'ip_address' => request()->ip() ?? '127.0.0.1',
                ]);
            });

            return redirect('/admin/payouts/manage')
                ->with('warning', "Payout request {$payout->reference_code} was cancelled and returned to unsettled balance.");
        }

        // Guard against over-disbursing a shop beyond its unsettled 90% net escrow allocation
        if ($payout->shop_id) {
            $shopSummary = self::computeShopEscrowSummary([(int) $payout->shop_id]);
            if ((float) $payout->amount > ($shopSummary['unsettled_balance'] + 0.05)) {
                return redirect('/admin/payouts/manage')->with(
                    'warning',
                    "Requested amount (৳" . number_format((float) $payout->amount, 2) . ") exceeds {$payout->shop->name}'s unsettled net escrow balance (৳" . number_format($shopSummary['unsettled_balance'], 2) . ")."
                );
            }
        }

        DB::transaction(function () use ($payout, $txnRef, $adminNote) {
            $now = now();
            $channel = $payout->payout_method
                ?: ($payout->shop?->vendorProfile?->payout_method ?: ($payout->deliveryAgent?->payout_method ?: 'BKASH'));
            $account = $payout->payout_account
                ?: ($payout->shop?->vendorProfile?->payout_account_number ?: ($payout->deliveryAgent?->payout_account_number ?: 'Sandbox-MFS'));

            $payout->update([
                'payout_method' => $channel,
                'payout_account' => $account,
                'status' => 'PAID',
                'transaction_ref' => $txnRef,
                'processed_by_admin_id' => auth()->id(),
                'paid_at' => $now,
                'notes' => $adminNote !== ''
                    ? $adminNote
                    : ($payout->notes ?: "Disbursed via {$channel} ({$account}) • Ref {$txnRef}"),
            ]);

            if ($payout->shop_id) {
                $latestPaymentId = FinancialLedger::where('shop_id', $payout->shop_id)
                    ->where('entry_type', 'VENDOR_EARNING')
                    ->whereNotNull('payment_id')
                    ->latest('id')
                    ->value('payment_id');

                $shopLabel = $payout->shop?->name ?? "Shop #{$payout->shop_id}";
                AdminLedgerController::logEntry(
                    'VENDOR_PAYOUT',
                    'DEBIT',
                    (float) $payout->amount,
                    "100% vendor escrow payout disbursed to {$shopLabel} via {$channel} ({$payout->reference_code} / {$txnRef})",
                    [
                        'shop_id' => (int) $payout->shop_id,
                        'payment_id' => $latestPaymentId,
                        'vendor_payout_id' => (int) $payout->id,
                    ]
                );
            } elseif ($payout->delivery_agent_id) {
                $riderLabel = $payout->deliveryAgent?->user?->name ?? "Courier #{$payout->delivery_agent_id}";
                AdminLedgerController::logEntry(
                    'DELIVERY_PAYOUT',
                    'DEBIT',
                    (float) $payout->amount,
                    "Courier wallet withdrawal disbursed to {$riderLabel} via {$channel} ({$payout->reference_code} / {$txnRef})",
                    [
                        'vendor_payout_id' => (int) $payout->id,
                    ]
                );

                $matched = RiderEarnings::where('delivery_agent_id', $payout->delivery_agent_id)
                    ->where('payout_status', 'requested')
                    ->when($payout->reference_code, fn ($q) => $q->where('payout_reference', $payout->reference_code))
                    ->update(['payout_status' => 'settled']);

                if ($matched === 0) {
                    RiderEarnings::where('delivery_agent_id', $payout->delivery_agent_id)
                        ->whereIn('payout_status', ['requested', 'unpaid'])
                        ->update([
                            'payout_status' => 'settled',
                            'payout_reference' => $payout->reference_code,
                        ]);
                }
            }

            AuditLog::create([
                'actor_id' => auth()->id(),
                'action' => 'disburse_payout',
                'target_resource' => "vendor_payouts:{$payout->id}",
                'payload_before' => ['status' => 'PENDING'],
                'payload_after' => [
                    'status' => 'PAID',
                    'amount' => (float) $payout->amount,
                    'channel' => $channel,
                    'transaction_ref' => $txnRef,
                ],
                'ip_address' => request()->ip() ?? '127.0.0.1',
            ]);
        });

        $recipientUser = $payout->shop?->vendorProfile?->user ?? $payout->deliveryAgent?->user;
        if ($recipientUser) {
            try {
                $notifier->notifyUser(
                    user: $recipientUser,
                    eventType: 'PAYOUT_DISBURSED',
                    title: "Payout Disbursed (৳" . number_format((float) $payout->amount, 2) . ")",
                    message: "Meramot Treasury disbursed BDT " . number_format((float) $payout->amount, 2) . " via {$payout->payout_method} (Ref: {$payout->transaction_ref}).",
                    actionUrl: $payout->shop_id ? '/vendor/dashboard?tab=payouts' : '/delivery/earnings',
                    severity: 'success',
                    sendEmail: true,
                    sendSms: true
                );
            } catch (\Throwable $e) {
                // Non-blocking notification
            }
        }

        return redirect('/admin/payouts/manage')->with(
            'success',
            "Disbursed ৳" . number_format((float) $payout->amount, 2) . " ({$payout->reference_code} • TXN {$txnRef}) and recorded DEBIT in Financial Ledger."
        );
    }

    /**
     * Direct 1-click Admin settlement of an unsettled workshop's 90% net balance.
     * Route: POST /admin/payouts/settle-shop
     */
    public function settleShopDirect(Request $request, MultiChannelNotificationService $notifier)
    {
        $validated = $request->validate([
            'shop_id' => 'required|integer|exists:repair_shops,id',
        ]);

        $shop = RepairShop::with('vendorProfile.user')->findOrFail($validated['shop_id']);
        $summary = self::computeShopEscrowSummary([$shop->id]);

        if ($summary['unsettled_balance'] <= 0.009) {
            return redirect('/admin/payouts/manage')
                ->with('warning', "{$shop->name} has no unsettled vendor escrow balance right now.");
        }

        $vp = $shop->vendorProfile;
        $method = $vp?->payout_method ?: 'BKASH';
        $account = $vp?->payout_account_number ?: ($vp?->phone ?: '01700000000');

        $payout = VendorPayout::where('shop_id', $shop->id)
            ->where('status', 'PENDING')
            ->orderBy('id')
            ->first();

        if (!$payout) {
            $ratePct = ServicePackageController::resolveCommissionRatePct($shop);
            $commissionRef = round($summary['unsettled_balance'] * ($ratePct / 100.0), 2);
            $grossRef = round($summary['unsettled_balance'] + $commissionRef, 2);
            $payout = VendorPayout::create([
                'shop_id' => $shop->id,
                'amount' => $summary['unsettled_balance'],
                'gross_reference_amount' => $grossRef,
                'commission_deducted' => $commissionRef,
                'currency' => 'BDT',
                'payout_method' => $method,
                'payout_account' => $account,
                'status' => 'PENDING',
                'reference_code' => 'VND-DIR-' . $shop->id . '-' . strtoupper(Str::random(5)),
                'notes' => "Direct Admin settlement for {$shop->name} (100% vendor earning; {$ratePct}% buyer platform fee)",
            ]);
        } else {
            $payout->update(['amount' => $summary['unsettled_balance']]);
        }

        return $this->disbursePayout($request, $payout->id, $notifier);
    }

    /**
     * Save Vendor Payout Account Preferences (bKash / Nagad / Rocket / Bank).
     * Route: POST /vendor/payouts/settings
     */
    public function saveVendorSettings(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect('/login');
        }

        if ($user->role !== 'vendor' && $user->role !== 'admin') {
            abort(403, 'Approved vendor account required.');
        }

        $vp = VendorProfile::where('user_id', $user->id)->first();
        if (!$vp) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Vendor profile not found.'], 403)
                : redirect()->route('vendor.apply')->with('error', 'Vendor profile not found.');
        }

        if ($user->role === 'vendor' && $vp->verification_status !== 'approved') {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Vendor approval is required before configuring payouts.'], 403)
                : redirect()->route('vendor.onboarding')->with('warning', 'Your vendor profile must be approved before configuring payouts.');
        }

        $validated = $request->validate([
            'payout_method' => 'required|string|in:BKASH,NAGAD,ROCKET,BANK',
            'payout_account_name' => 'nullable|string|max:120',
            'payout_account_number' => 'required|string|min:6|max:60',
            'payout_bank_name' => 'nullable|string|max:120',
            'payout_branch_name' => 'nullable|string|max:120',
        ]);

        $vp->update([
            'payout_method' => strtoupper($validated['payout_method']),
            'payout_account_name' => $validated['payout_account_name'] ?? $user->name,
            'payout_account_number' => trim($validated['payout_account_number']),
            'payout_bank_name' => $validated['payout_bank_name'] ?? null,
            'payout_branch_name' => $validated['payout_branch_name'] ?? null,
        ]);

        return redirect('/vendor/dashboard?tab=payouts')
            ->with('success', 'Workshop payout destination saved (' . strtoupper($validated['payout_method']) . ' • ' . $vp->payout_account_number . ').');
    }

    /**
     * Vendor requests withdrawal of available 90% net escrow earnings.
     * Route: POST /vendor/payouts/request
     */
    public function requestVendorPayout(Request $request, MultiChannelNotificationService $notifier)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect('/login');
        }

        if ($user->role !== 'vendor' && $user->role !== 'admin') {
            abort(403, 'Approved vendor account required.');
        }

        $vp = VendorProfile::with('shops')->where('user_id', $user->id)->first();
        if ($user->role === 'vendor') {
            if (!$vp) {
                return $request->expectsJson()
                    ? response()->json(['status' => 'error', 'message' => 'Vendor profile not found.'], 403)
                    : redirect()->route('vendor.apply');
            }
            if ($vp->verification_status !== 'approved') {
                return $request->expectsJson()
                    ? response()->json(['status' => 'error', 'message' => 'Vendor approval is required before requesting payouts.'], 403)
                    : redirect()->route('vendor.onboarding')->with('warning', 'Your vendor profile must be approved before requesting payouts.');
            }
        }
        if (!$vp || $vp->shops->isEmpty()) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'No workshop branch available for payout withdrawal.'], 403)
                : redirect('/vendor/dashboard?tab=payouts')->with('error', 'No workshop branch available for payout withdrawal.');
        }

        $validated = $request->validate([
            'shop_id' => 'nullable|integer',
            'amount' => 'nullable|numeric|min:100',
            'payout_method' => 'nullable|string|in:BKASH,NAGAD,ROCKET,BANK',
            'payout_account_number' => 'nullable|string|min:6|max:60',
        ]);

        $targetShop = $validated['shop_id'] ?? null
            ? $vp->shops->firstWhere('id', (int) $validated['shop_id'])
            : $vp->shops->first();

        if (!$targetShop) {
            abort(403, 'Selected branch does not belong to your vendor profile.');
        }

        $method = strtoupper((string) ($validated['payout_method'] ?? $vp->payout_method ?? 'BKASH'));
        $account = trim((string) ($validated['payout_account_number'] ?? $vp->payout_account_number ?? $vp->phone ?? $user->phone ?? ''));

        if ($account === '') {
            return redirect('/vendor/dashboard?tab=payouts')->withErrors([
                'payout_account_number' => 'Please configure your bKash, Nagad, or bank account number before requesting withdrawal.',
            ]);
        }

        $txResult = DB::transaction(function () use ($targetShop, $vp, $validated, $method, $account, $user) {
            /** @var RepairShop $lockedShop */
            $lockedShop = RepairShop::with('vendorProfile')
                ->whereKey($targetShop->id)
                ->lockForUpdate()
                ->firstOrFail();

            $summary = self::computeShopEscrowSummary([$lockedShop->id]);
            $available = $summary['available_to_request'];

            if ($available < 100.0) {
                return [
                    'ok' => false,
                    'available' => $available,
                    'shop_name' => $lockedShop->name,
                ];
            }

            $requestAmount = isset($validated['amount']) && (float) $validated['amount'] > 0
                ? min($available, round((float) $validated['amount'], 2))
                : $available;

            $vp->update([
                'payout_method' => $method,
                'payout_account_number' => $account,
            ]);

            $ratePct = ServicePackageController::resolveCommissionRatePct($lockedShop);
            $commissionRef = round($requestAmount * ($ratePct / 100.0), 2);
            $grossRef = round($requestAmount + $commissionRef, 2);
            $refCode = 'VND-PYT-' . $lockedShop->id . '-' . strtoupper(Str::random(5));

            $payout = VendorPayout::create([
                'shop_id' => $lockedShop->id,
                'amount' => $requestAmount,
                'gross_reference_amount' => $grossRef,
                'commission_deducted' => $commissionRef,
                'currency' => 'BDT',
                'payout_method' => $method,
                'payout_account' => $account,
                'status' => 'PENDING',
                'reference_code' => $refCode,
                'notes' => "Vendor withdrawal request for {$lockedShop->name} (100% vendor price earning; {$ratePct}% buyer platform fee excl. delivery)",
            ]);

            AuditLog::create([
                'actor_id' => $user->id,
                'action' => 'vendor_payout_requested',
                'target_resource' => "vendor_payouts:{$payout->id}",
                'payload_before' => ['available_balance' => $available],
                'payload_after' => [
                    'reference_code' => $refCode,
                    'amount' => $requestAmount,
                    'method' => $method,
                    'shop_id' => $lockedShop->id,
                ],
                'ip_address' => request()->ip() ?? '127.0.0.1',
            ]);

            return [
                'ok' => true,
                'payout' => $payout,
                'ref_code' => $refCode,
                'request_amount' => $requestAmount,
                'shop_name' => $lockedShop->name,
                'shop_id' => $lockedShop->id,
            ];
        });

        if (!$txResult['ok']) {
            return redirect('/vendor/dashboard?tab=payouts&shop_id=' . $targetShop->id)
                ->with('warning', "Available withdrawable net balance for {$txResult['shop_name']} is ৳" . number_format($txResult['available'], 2) . " (minimum ৳100.00 required).");
        }

        $refCode = $txResult['ref_code'];
        $requestAmount = $txResult['request_amount'];

        try {
            $notifier->notifyUser(
                user: $user,
                eventType: 'VENDOR_PAYOUT_REQUESTED',
                title: "Payout Request Queued ({$refCode})",
                message: "Your net withdrawal request of BDT " . number_format($requestAmount, 2) . " for {$txResult['shop_name']} has been submitted to Meramot Treasury.",
                actionUrl: '/vendor/dashboard?tab=payouts',
                severity: 'info',
                sendEmail: true,
                sendSms: false
            );
        } catch (\Throwable $e) {
            // Non-blocking notification
        }

        return redirect('/vendor/dashboard?tab=payouts&shop_id=' . $txResult['shop_id'])->with(
            'success',
            "Withdrawal request {$refCode} for ৳" . number_format($requestAmount, 2) . " queued for Admin disbursement ({$method} • {$account})."
        );
    }
}
