<?php

namespace App\Services;

use App\Http\Controllers\ServicePackageController;
use App\Http\Controllers\VendorPayoutController;
use App\Models\Bid;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopReview;
use App\Models\ShopService;
use App\Models\SparePartListing;
use App\Models\VendorProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature R15: Vendor Financial Analytics & Multi-Branch Performance Service
 * Authoritative shared computation layer for Web Dashboard, JSON API, and CSV Export.
 */
class VendorAnalyticsService
{
    public const VALID_PERIODS = ['7d', '30d', '90d', 'all'];

    /**
     * Build complete analytics payload for a vendor profile, optionally scoped to a single branch and period.
     */
    public function buildAnalytics(
        VendorProfile $vendorProfile,
        int|string|null $shopIdParam = 'all',
        ?string $period = 'all'
    ): array {
        $normalizedPeriod = $this->normalizePeriod($period);
        $cutoff = $this->resolvePeriodCutoff($normalizedPeriod);

        $branches = $vendorProfile->shops()->orderBy('id')->get();
        $activeBranch = $this->resolveScopedBranch($vendorProfile, $branches, $shopIdParam);
        $scopedBranches = $activeBranch ? collect([$activeBranch]) : $branches;
        $scopedShopIds = $scopedBranches->pluck('id')->map(fn ($id) => (int) $id)->all();

        $scopeMode = $activeBranch
            ? 'single_branch'
            : ($branches->count() > 1 ? 'multi_branch_rollup' : 'single_shop');

        $ratePct = $vendorProfile->effectiveCommissionRatePct();

        // 1. Bidding Win Rates (filtered by bids.created_at)
        $bidding = $this->computeBiddingMetrics($scopedShopIds, $cutoff);

        // 2. Lifetime Escrow Balances (unfiltered) + Period-Filtered Financials
        $lifetimeEscrowRaw = VendorPayoutController::computeShopEscrowSummary($scopedShopIds);
        $lifetimeEscrow = [
            'gross_inflow' => round((float) ($lifetimeEscrowRaw['gross_inflow'] ?? 0), 2),
            'net_allocated' => round((float) ($lifetimeEscrowRaw['net_allocated'] ?? 0), 2),
            'counter_cash_commission_offset' => round((float) ($lifetimeEscrowRaw['cod_commission_owed'] ?? 0), 2),
            'commission_deducted' => round((float) ($lifetimeEscrowRaw['commission_deducted'] ?? 0), 2),
            'paid_out' => round((float) ($lifetimeEscrowRaw['paid_out'] ?? 0), 2),
            'pending_requested' => round((float) ($lifetimeEscrowRaw['pending_requested'] ?? 0), 2),
            'unsettled_balance' => round((float) ($lifetimeEscrowRaw['unsettled_balance'] ?? 0), 2),
            'available_to_request' => round((float) ($lifetimeEscrowRaw['available_to_request'] ?? 0), 2),
        ];

        $periodFinancials = $this->computePeriodFinancials($scopedShopIds, $cutoff, $ratePct);

        $financials = [
            'commission_rate_pct' => $ratePct,
            'period_revenue' => $periodFinancials['period_revenue'],
            'period_counter_cash_gross' => $periodFinancials['period_counter_cash_gross'],
            'period_counter_cash_commission_offset' => $periodFinancials['period_counter_cash_commission_offset'],
            'period_refund_clawback' => $periodFinancials['period_refund_clawback'],
            'period_net_earnings_after_offsets' => $periodFinancials['period_net_earnings_after_offsets'],
            'lifetime_escrow' => $lifetimeEscrow,
        ];

        // 3. Order Archetypes + Turnaround & SLA Metrics
        $jobs = $this->loadScopedJobs($scopedShopIds, $cutoff);
        $unjobbedRequests = $this->loadScopedUnjobbedRequests($scopedShopIds, $cutoff);

        $archetypeBreakdown = $this->computeArchetypeBreakdown($jobs, $unjobbedRequests, $scopedShopIds);
        $turnaroundSla = $this->computeTurnaroundAndSla($jobs);

        // 4. Ratings Breakdown (visible ShopReviews filtered by shop_reviews.created_at, with legacy profile fallback when 'all')
        $ratings = $this->computeRatingsBreakdown($vendorProfile, $scopedBranches, $scopedShopIds, $cutoff, $normalizedPeriod);

        // 5. Multi-Branch Rollup
        $branchRollup = $this->computeBranchRollup($scopedBranches, $cutoff, $normalizedPeriod);

        // 6. Overview Earnings Trend + Services & Spare Parts Demand/Popularity Matrices
        $overview = $this->computeOverviewTrendAndCatalogMetrics(
            $vendorProfile,
            $scopedShopIds,
            $cutoff,
            $normalizedPeriod
        );

        return [
            'vendor_profile_id' => (int) $vendorProfile->id,
            'shop_name' => (string) $vendorProfile->shop_name,
            'scope' => [
                'mode' => $scopeMode,
                'selected_shop_id' => $activeBranch ? (int) $activeBranch->id : 'all',
                'branch_count' => $branches->count(),
                'period' => $normalizedPeriod,
            ],
            // Backward-compatible top-level keys (OrderArchetypeAndCodWorkflowTest)
            'total_bids_submitted' => $bidding['total_bids'],
            'accepted_jobs' => $bidding['accepted_bids'],
            'bidding_win_rate_percentage' => $bidding['win_rate_pct'],
            'average_rating' => $ratings['average_rating'],
            'platform_commission_rate' => $vendorProfile->commission_rate !== null
                ? (float) $vendorProfile->commission_rate
                : $ratePct,
            // Structured R15 analytics sections
            'bidding' => $bidding,
            'financials' => $financials,
            'archetype_breakdown' => $archetypeBreakdown,
            'turnaround_sla' => $turnaroundSla,
            'ratings' => $ratings,
            'branch_rollup' => $branchRollup,
            // Preserved Vendor Overview sections
            'commission_rate_pct' => $ratePct,
            'earnings_trend' => $overview['earnings_trend'],
            'services' => $overview['services'],
            'spare_parts' => $overview['spare_parts'],
        ];
    }

    public function normalizePeriod(?string $period): string
    {
        $clean = strtolower(trim((string) $period));
        return in_array($clean, self::VALID_PERIODS, true) ? $clean : 'all';
    }

    private function resolvePeriodCutoff(string $period): ?Carbon
    {
        return match ($period) {
            '7d' => now()->copy()->subDays(7),
            '30d' => now()->copy()->subDays(30),
            '90d' => now()->copy()->subDays(90),
            default => null,
        };
    }

    private function resolveScopedBranch(
        VendorProfile $vendorProfile,
        Collection $branches,
        int|string|null $shopIdParam
    ): ?RepairShop {
        $raw = trim((string) ($shopIdParam ?? 'all'));
        if ($raw === '' || strtolower($raw) === 'all') {
            return null;
        }

        if (!ctype_digit($raw)) {
            abort(404, 'Invalid branch identifier.');
        }

        $branchId = (int) $raw;
        $owned = $branches->firstWhere('id', $branchId);
        if ($owned) {
            return $owned;
        }

        if (RepairShop::where('id', $branchId)->exists()) {
            abort(403, 'Selected branch does not belong to this vendor.');
        }

        abort(404, 'Workshop branch not found.');
    }

    /**
     * Compute bidding win rate strictly scoped to `bids.shop_id` and `bids.created_at`.
     */
    private function computeBiddingMetrics(array $shopIds, ?Carbon $cutoff): array
    {
        if (empty($shopIds)) {
            return [
                'total_bids' => 0,
                'accepted_bids' => 0,
                'active_bids' => 0,
                'declined_bids' => 0,
                'withdrawn_bids' => 0,
                'win_rate_pct' => 0.0,
            ];
        }

        $baseQuery = Bid::whereIn('shop_id', $shopIds);
        if ($cutoff !== null) {
            $baseQuery->where('created_at', '>=', $cutoff);
        }

        $countsByStatus = (clone $baseQuery)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $total = 0;
        $accepted = 0;
        $active = 0;
        $declined = 0;
        $withdrawn = 0;

        foreach ($countsByStatus as $status => $count) {
            $cnt = (int) $count;
            $total += $cnt;
            switch (strtoupper(trim((string) $status))) {
                case 'ACCEPTED':
                    $accepted += $cnt;
                    break;
                case 'ACTIVE':
                    $active += $cnt;
                    break;
                case 'DECLINED':
                    $declined += $cnt;
                    break;
                case 'WITHDRAWN':
                    $withdrawn += $cnt;
                    break;
            }
        }

        $winRate = $total > 0 ? round(($accepted / $total) * 100, 2) : 0.0;

        return [
            'total_bids' => $total,
            'accepted_bids' => $accepted,
            'active_bids' => $active,
            'declined_bids' => $declined,
            'withdrawn_bids' => $withdrawn,
            'win_rate_pct' => $winRate,
        ];
    }

    /**
     * Compute period-filtered revenue, counter-cash gross, counter-cash commission offsets, and refund clawbacks.
     */
    private function computePeriodFinancials(array $shopIds, ?Carbon $cutoff, float $fallbackRatePct): array
    {
        if (empty($shopIds)) {
            return [
                'period_revenue' => 0.0,
                'period_counter_cash_gross' => 0.0,
                'period_counter_cash_commission_offset' => 0.0,
                'period_refund_clawback' => 0.0,
                'period_net_earnings_after_offsets' => 0.0,
            ];
        }

        $paidInvoicesQuery = Invoice::with(['repairRequest.payments', 'repairRequest.repairJob'])
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'PAID');

        if ($cutoff !== null) {
            $paidInvoicesQuery->whereRaw('COALESCE(paid_at, issued_at, created_at) >= ?', [$cutoff]);
        }

        $paidInvoices = $paidInvoicesQuery->get();
        $periodRevenue = round((float) $paidInvoices->sum('subtotal_amount'), 2);

        $counterCashGross = 0.0;
        $counterCashRequestIdsWithInvoice = [];

        foreach ($paidInvoices as $inv) {
            $req = $inv->repairRequest;
            if (!$req) {
                continue;
            }
            $hasPaidCash = $req->payments->contains(
                fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PAID'
                    && strtoupper((string) ($p->payment_method ?? '')) === 'CASH'
            );
            $isCash = $hasPaidCash || strtoupper((string) ($req->payment_method ?? '')) === 'CASH';
            if ($isCash && !$req->hasReturnCourierLeg()) {
                $counterCashGross += (float) $inv->subtotal_amount;
                $counterCashRequestIdsWithInvoice[(int) $req->id] = true;
            }
        }

        // Include paid counter-cash transactions lacking a paid invoice row if any exist
        $extraCashTxnsQuery = PaymentTransaction::with(['repairRequest.repairJob', 'repairRequest.requestedShop.vendorProfile'])
            ->where('status', 'PAID')
            ->where('payment_method', 'CASH')
            ->whereHas('repairRequest', function ($rq) use ($shopIds) {
                $rq->where(function ($sub) use ($shopIds) {
                    $sub->whereIn('requested_shop_id', $shopIds)
                        ->orWhereHas('repairJob', fn ($jq) => $jq->whereIn('shop_id', $shopIds));
                });
            });
        if ($cutoff !== null) {
            $extraCashTxnsQuery->whereRaw('COALESCE(paid_at, created_at) >= ?', [$cutoff]);
        }
        foreach ($extraCashTxnsQuery->get() as $txn) {
            $req = $txn->repairRequest;
            if (!$req || isset($counterCashRequestIdsWithInvoice[(int) $req->id])) {
                continue;
            }
            if (!$req->hasReturnCourierLeg()) {
                $pricing = OrderPricingEngine::forRepairRequest($req);
                $counterCashGross += (float) ($pricing['items_subtotal'] ?? 0);
                $counterCashRequestIdsWithInvoice[(int) $req->id] = true;
            }
        }

        $hasHiddenAt = Schema::hasColumn('financial_ledgers', 'hidden_at');

        $offsetQuery = FinancialLedger::whereIn('shop_id', $shopIds)
            ->where('entry_type', 'ADJUSTMENT')
            ->where('direction', 'DEBIT')
            ->when($hasHiddenAt, fn ($q) => $q->whereNull('hidden_at'))
            ->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", ['%counter cash commission offset%'])
                    ->orWhereHas('payment', fn ($pq) => $pq->where('payment_method', 'CASH'));
            });

        if ($cutoff !== null) {
            $offsetQuery->whereRaw('COALESCE(effective_at, created_at) >= ?', [$cutoff]);
        }

        $periodCounterCashOffset = round((float) $offsetQuery->sum('amount'), 2);
        $refundClawback = $this->computePeriodRefundClawback($shopIds, $cutoff, $fallbackRatePct, $hasHiddenAt);
        $periodNetAfterOffsets = round($periodRevenue - $periodCounterCashOffset - $refundClawback['net_offset'], 2);

        return [
            'period_revenue' => $periodRevenue,
            'period_counter_cash_gross' => round($counterCashGross, 2),
            'period_counter_cash_commission_offset' => $periodCounterCashOffset,
            'period_refund_clawback' => $refundClawback['total'],
            'period_net_earnings_after_offsets' => $periodNetAfterOffsets,
        ];
    }

    /**
     * @return array{total: float, net_offset: float}
     */
    private function computePeriodRefundClawback(
        array $shopIds,
        ?Carbon $cutoff,
        float $fallbackRatePct,
        bool $hasHiddenAt
    ): array {
        $refundQuery = FinancialLedger::with('payment:id,invoice_id,repair_request_id')
            ->whereIn('shop_id', $shopIds)
            ->where('entry_type', 'REFUND')
            ->when($hasHiddenAt, fn ($q) => $q->whereNull('hidden_at'));

        if ($cutoff !== null) {
            $refundQuery->whereRaw('COALESCE(effective_at, created_at) >= ?', [$cutoff]);
        }

        $refundRows = $refundQuery->get(['shop_id', 'payment_id', 'invoice_id', 'amount']);
        if ($refundRows->isEmpty()) {
            return ['total' => 0.0, 'net_offset' => 0.0];
        }

        $paymentIds = $refundRows->pluck('payment_id')->filter()->unique()->values()->all();
        $escrowRefundsByPayment = !empty($paymentIds)
            ? DB::table('escrow_ledgers')
                ->whereIn('payment_id', $paymentIds)
                ->where('action', 'REFUND')
                ->select(
                    'payment_id',
                    DB::raw('SUM(vendor_net_amount) as vendor_clawback')
                )
                ->groupBy('payment_id')
                ->get()
                ->keyBy('payment_id')
            : collect();

        $invoiceIds = $refundRows->pluck('invoice_id')
            ->merge($refundRows->map(fn ($r) => $r->payment?->invoice_id))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $invoiceStatusById = !empty($invoiceIds)
            ? Invoice::whereIn('id', $invoiceIds)->pluck('status', 'id')
            : collect();

        $requestIdsWithoutInvoice = $refundRows
            ->filter(fn ($r) => !$r->invoice_id && !$r->payment?->invoice_id && $r->payment?->repair_request_id)
            ->map(fn ($r) => (int) $r->payment->repair_request_id)
            ->unique()
            ->values()
            ->all();
        $invoiceStatusByRequestId = !empty($requestIdsWithoutInvoice)
            ? Invoice::whereIn('repair_request_id', $requestIdsWithoutInvoice)
                ->orderBy('id')
                ->pluck('status', 'repair_request_id')
            : collect();

        $shopRates = RepairShop::with('vendorProfile')
            ->whereIn('id', $shopIds)
            ->get()
            ->mapWithKeys(fn ($s) => [(int) $s->id => ServicePackageController::resolveCommissionRatePct($s) / 100.0]);

        $totalClawback = 0.0;
        $nonRefundedInvoiceClawback = 0.0;
        foreach ($refundRows as $row) {
            $pId = (int) ($row->payment_id ?? 0);
            $sId = (int) ($row->shop_id ?? 0);
            $amt = (float) $row->amount;

            if ($pId > 0 && $escrowRefundsByPayment->has($pId)) {
                $clawback = round((float) ($escrowRefundsByPayment->get($pId)->vendor_clawback ?? 0), 2);
            } else {
                $r = (float) ($shopRates[$sId] ?? ($fallbackRatePct / 100.0));
                $clawback = round($amt / (1.0 + $r), 2);
            }

            $totalClawback += $clawback;

            $invId = $row->invoice_id ?: $row->payment?->invoice_id;
            $invStatus = $invId
                ? strtoupper((string) ($invoiceStatusById[$invId] ?? ''))
                : ($row->payment?->repair_request_id
                    ? strtoupper((string) ($invoiceStatusByRequestId[$row->payment->repair_request_id] ?? ''))
                    : '');

            if ($invStatus !== 'REFUNDED') {
                $nonRefundedInvoiceClawback += $clawback;
            }
        }

        return [
            'total' => round($totalClawback, 2),
            'net_offset' => round($nonRefundedInvoiceClawback, 2),
        ];
    }

    private function loadScopedJobs(array $shopIds, ?Carbon $cutoff): Collection
    {
        if (empty($shopIds)) {
            return collect();
        }

        $query = RepairJob::with([
            'repairRequest.payments',
            'repairRequest.invoices',
            'repairRequest.requestedShop.vendorProfile',
            'repairRequest.bids.shop.vendorProfile',
            'acceptedBid',
            'shop.vendorProfile',
        ])
            ->whereIn('shop_id', $shopIds)
            ->where('status', '!=', 'CANCELLED')
            ->whereHas('repairRequest', function ($rq) {
                $rq->whereNotIn('status', [
                    RepairRequest::STATUS_CANCELLED,
                    RepairRequest::STATUS_REJECTED,
                ]);
            });

        if ($cutoff !== null) {
            $query->whereRaw('COALESCE(repair_jobs.completed_at, repair_jobs.created_at) >= ?', [$cutoff]);
        }

        return $query->get();
    }

    private function loadScopedUnjobbedRequests(array $shopIds, ?Carbon $cutoff): Collection
    {
        if (empty($shopIds)) {
            return collect();
        }

        $query = RepairRequest::with([
            'payments',
            'invoices',
            'requestedShop.vendorProfile',
            'bids.shop.vendorProfile',
        ])
            ->whereIn('requested_shop_id', $shopIds)
            ->doesntHave('repairJob')
            ->whereNotIn('status', [
                RepairRequest::STATUS_CANCELLED,
                RepairRequest::STATUS_REJECTED,
            ]);

        if ($cutoff !== null) {
            $query->where('created_at', '>=', $cutoff);
        }

        return $query->get();
    }

    /**
     * Classify every scoped order into all 4 canonical archetypes using OrderWorkflowResolver::resolveArchetype().
     */
    private function computeArchetypeBreakdown(
        Collection $jobs,
        Collection $unjobbedRequests,
        array $scopedShopIds
    ): array {
        $defs = [
            OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL => 'Spare Parts Retail',
            OrderWorkflowResolver::ARCHETYPE_SPARE_PART_WITH_INSTALL => 'Parts + Installation',
            OrderWorkflowResolver::ARCHETYPE_DIRECT_SERVICE => 'Direct Service Package',
            OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR => 'Custom Repair Bid',
        ];

        $buckets = [];
        foreach ($defs as $key => $label) {
            $buckets[$key] = [
                'archetype' => $key,
                'label' => $label,
                'total_orders' => 0,
                'completed_orders' => 0,
                'active_orders' => 0,
                'revenue' => 0.0,
                'share_pct' => 0.0,
            ];
        }

        $seenRequestIds = [];

        foreach ($jobs as $job) {
            $req = $job->repairRequest;
            if (!$req) {
                continue;
            }
            $seenRequestIds[(int) $req->id] = true;
            if (!$req->relationLoaded('repairJob')) {
                $req->setRelation('repairJob', $job);
            }

            $archetype = OrderWorkflowResolver::resolveArchetype($req);
            if (!isset($buckets[$archetype])) {
                $archetype = OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR;
            }

            $reqStatus = strtoupper((string) ($req->status ?? ''));
            $isCompleted = strtoupper((string) $job->status) === 'COMPLETED'
                || in_array($reqStatus, [RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER], true);

            $revenue = $this->resolveOrderVendorRevenue($req, $scopedShopIds, $isCompleted);

            $buckets[$archetype]['total_orders']++;
            if ($isCompleted) {
                $buckets[$archetype]['completed_orders']++;
            } else {
                $buckets[$archetype]['active_orders']++;
            }
            $buckets[$archetype]['revenue'] = round($buckets[$archetype]['revenue'] + $revenue, 2);
        }

        foreach ($unjobbedRequests as $req) {
            if (isset($seenRequestIds[(int) $req->id])) {
                continue;
            }

            $archetype = OrderWorkflowResolver::resolveArchetype($req);
            if (!isset($buckets[$archetype])) {
                $archetype = OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR;
            }

            $reqStatus = strtoupper((string) ($req->status ?? ''));
            $isCompleted = in_array($reqStatus, [RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER], true);
            $revenue = $this->resolveOrderVendorRevenue($req, $scopedShopIds, $isCompleted);

            $buckets[$archetype]['total_orders']++;
            if ($isCompleted) {
                $buckets[$archetype]['completed_orders']++;
            } else {
                $buckets[$archetype]['active_orders']++;
            }
            $buckets[$archetype]['revenue'] = round($buckets[$archetype]['revenue'] + $revenue, 2);
        }

        $grandTotalOrders = array_sum(array_column($buckets, 'total_orders'));
        foreach ($buckets as $key => $row) {
            $buckets[$key]['share_pct'] = $grandTotalOrders > 0
                ? round(($row['total_orders'] / $grandTotalOrders) * 100, 2)
                : 0.0;
        }

        return array_values($buckets);
    }

    private function resolveOrderVendorRevenue(RepairRequest $req, array $scopedShopIds, bool $isCompleted): float
    {
        $paidInvoices = $req->invoices
            ->filter(fn ($inv) => strtoupper((string) ($inv->status ?? '')) === 'PAID'
                && ($inv->shop_id === null || in_array((int) $inv->shop_id, $scopedShopIds, true)));

        if ($paidInvoices->isNotEmpty()) {
            return round((float) $paidInvoices->sum('subtotal_amount'), 2);
        }

        $hasPaidTxn = $req->payments->contains(fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PAID');
        if ($isCompleted || $hasPaidTxn) {
            $pricing = OrderPricingEngine::forRepairRequest($req);
            return round((float) ($pricing['items_subtotal'] ?? 0), 2);
        }

        return 0.0;
    }

    /**
     * Compute job turnaround & SLA compliance across completed and active jobs.
     */
    private function computeTurnaroundAndSla(Collection $jobs): array
    {
        if ($jobs->isEmpty()) {
            return [
                'completed_jobs' => 0,
                'active_jobs' => 0,
                'avg_turnaround_hours' => 0.0,
                'avg_turnaround_days' => 0.0,
                'sla_evaluated_jobs' => 0,
                'sla_on_time_jobs' => 0,
                'sla_compliance_pct' => null,
            ];
        }

        $packageIds = [];
        $serviceIds = [];
        foreach ($jobs as $job) {
            if (is_array($job->final_quote_items)) {
                foreach ($job->final_quote_items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    if (!empty($item['package_id'])) {
                        $packageIds[] = (int) $item['package_id'];
                    }
                    if (!empty($item['service_id'])) {
                        $serviceIds[] = (int) $item['service_id'];
                    }
                }
            }
            if ($job->repairRequest?->requested_service_id) {
                $serviceIds[] = (int) $job->repairRequest->requested_service_id;
            }
        }

        $packagesById = !empty($packageIds)
            ? ServicePackage::whereIn('id', array_unique($packageIds))->get()->keyBy('id')
            : collect();
        $servicesById = !empty($serviceIds)
            ? ShopService::whereIn('id', array_unique($serviceIds))->get()->keyBy('id')
            : collect();

        $completedCount = 0;
        $activeCount = 0;
        $turnaroundHoursList = [];
        $slaEvaluated = 0;
        $slaOnTime = 0;

        foreach ($jobs as $job) {
            $reqStatus = strtoupper((string) ($job->repairRequest?->status ?? ''));
            $isCompleted = strtoupper((string) $job->status) === 'COMPLETED'
                || in_array($reqStatus, [RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER], true);

            if (!$isCompleted) {
                $activeCount++;
                continue;
            }

            $completedCount++;
            $start = $job->started_at
                ?? $job->repairRequest?->approved_at
                ?? $job->created_at
                ?? $job->repairRequest?->created_at;
            $end = $job->completed_at ?? $job->updated_at;

            if (!$start || !$end) {
                continue;
            }

            $startCarbon = $start instanceof Carbon ? $start : Carbon::parse($start);
            $endCarbon = $end instanceof Carbon ? $end : Carbon::parse($end);
            $hours = $endCarbon->gte($startCarbon)
                ? round($startCarbon->diffInSeconds($endCarbon) / 3600.0, 4)
                : 0.0;
            $turnaroundHoursList[] = $hours;

            $expectedHours = $this->resolveExpectedSlaHours($job, $packagesById, $servicesById);
            if ($expectedHours !== null && $expectedHours > 0) {
                $slaEvaluated++;
                if ($hours <= ($expectedHours + 0.001)) {
                    $slaOnTime++;
                }
            }
        }

        $avgHours = count($turnaroundHoursList) > 0
            ? round(array_sum($turnaroundHoursList) / count($turnaroundHoursList), 2)
            : 0.0;
        $avgDays = count($turnaroundHoursList) > 0
            ? round($avgHours / 24.0, 2)
            : 0.0;

        return [
            'completed_jobs' => $completedCount,
            'active_jobs' => $activeCount,
            'avg_turnaround_hours' => $avgHours,
            'avg_turnaround_days' => $avgDays,
            'sla_evaluated_jobs' => $slaEvaluated,
            'sla_on_time_jobs' => $slaOnTime,
            'sla_compliance_pct' => $slaEvaluated > 0 ? round(($slaOnTime / $slaEvaluated) * 100, 2) : null,
        ];
    }

    private function resolveExpectedSlaHours(
        RepairJob $job,
        Collection $packagesById,
        Collection $servicesById
    ): ?float {
        if ($job->acceptedBid && (int) ($job->acceptedBid->estimated_days ?? 0) > 0) {
            return (float) ((int) $job->acceptedBid->estimated_days * 24);
        }

        $maxHours = 0.0;
        if (is_array($job->final_quote_items)) {
            foreach ($job->final_quote_items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (!empty($item['package_id']) && $packagesById->has((int) $item['package_id'])) {
                    $pkgHours = (int) ($packagesById->get((int) $item['package_id'])->estimated_turnaround_hours ?? 0);
                    if ($pkgHours > 0) {
                        $maxHours = max($maxHours, (float) $pkgHours);
                        continue;
                    }
                }
                if (!empty($item['service_id']) && $servicesById->has((int) $item['service_id'])) {
                    $svc = $servicesById->get((int) $item['service_id']);
                    $svcDays = (int) ($svc->estimated_days_max ?? $svc->estimated_days_min ?? 0);
                    if ($svcDays > 0) {
                        $maxHours = max($maxHours, (float) ($svcDays * 24));
                        continue;
                    }
                }
                if (!empty($item['estimated_turnaround_hours']) && is_numeric($item['estimated_turnaround_hours'])) {
                    $maxHours = max($maxHours, (float) $item['estimated_turnaround_hours']);
                } elseif (!empty($item['duration']) && is_numeric($item['duration'])) {
                    $maxHours = max($maxHours, (float) $item['duration']);
                }
            }
        }

        if ($maxHours > 0) {
            return $maxHours;
        }

        if ($job->repairRequest?->requested_service_id && $servicesById->has((int) $job->repairRequest->requested_service_id)) {
            $svc = $servicesById->get((int) $job->repairRequest->requested_service_id);
            $svcDays = (int) ($svc->estimated_days_max ?? $svc->estimated_days_min ?? 0);
            if ($svcDays > 0) {
                return (float) ($svcDays * 24);
            }
        }

        return null;
    }

    /**
     * Compute ratings & 5->1 star distribution from visible ShopReviews (with seeded profile/branch fallback when 'all').
     */
    private function computeRatingsBreakdown(
        VendorProfile $vendorProfile,
        Collection $scopedBranches,
        array $scopedShopIds,
        ?Carbon $cutoff,
        string $period
    ): array {
        $dist = ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0];

        if (empty($scopedShopIds)) {
            return [
                'average_rating' => $period === 'all' && $vendorProfile->rating !== null
                    ? round((float) $vendorProfile->rating, 2)
                    : 0.0,
                'total_reviews' => 0,
                'star_distribution' => $dist,
            ];
        }

        $reviewsQuery = ShopReview::whereIn('repair_shop_id', $scopedShopIds)
            ->where('is_hidden', false);

        if ($cutoff !== null) {
            $reviewsQuery->where('created_at', '>=', $cutoff);
        }

        $reviews = $reviewsQuery->get(['rating']);

        if ($reviews->isNotEmpty()) {
            foreach ($reviews as $rev) {
                $star = max(1, min(5, (int) round((float) $rev->rating)));
                $dist[(string) $star]++;
            }

            return [
                'average_rating' => round((float) $reviews->avg('rating'), 2),
                'total_reviews' => $reviews->count(),
                'star_distribution' => $dist,
            ];
        }

        // Preserve legacy/seeded shop or vendor_profile rating when no ShopReview rows exist for 'all'
        if ($period === 'all') {
            $reviewedBranches = $scopedBranches->filter(fn ($b) => (int) ($b->review_count ?? 0) > 0);
            if ($reviewedBranches->isNotEmpty()) {
                $totalWeight = (int) $reviewedBranches->sum('review_count');
                $weightedSum = (float) $reviewedBranches->sum(fn ($b) => ((float) $b->rating) * (int) $b->review_count);
                $avg = $totalWeight > 0
                    ? round($weightedSum / $totalWeight, 2)
                    : round((float) $reviewedBranches->avg('rating'), 2);

                return [
                    'average_rating' => $avg,
                    'total_reviews' => $totalWeight,
                    'star_distribution' => $dist,
                ];
            }

            $ratedBranchAvg = $scopedBranches->filter(fn ($b) => (float) ($b->rating ?? 0) > 0)->avg('rating');
            $fallbackRating = $ratedBranchAvg !== null
                ? round((float) $ratedBranchAvg, 2)
                : ($vendorProfile->rating !== null ? round((float) $vendorProfile->rating, 2) : 0.0);

            return [
                'average_rating' => $fallbackRating,
                'total_reviews' => (int) $scopedBranches->sum('review_count'),
                'star_distribution' => $dist,
            ];
        }

        return [
            'average_rating' => 0.0,
            'total_reviews' => 0,
            'star_distribution' => $dist,
        ];
    }

    /**
     * Build per-branch comparison rows across scoped branches.
     */
    private function computeBranchRollup(Collection $scopedBranches, ?Carbon $cutoff, string $period): array
    {
        $rows = [];
        foreach ($scopedBranches as $branch) {
            $shopIds = [(int) $branch->id];
            $bidding = $this->computeBiddingMetrics($shopIds, $cutoff);
            $escrow = VendorPayoutController::computeShopEscrowSummary($shopIds);
            $jobs = $this->loadScopedJobs($shopIds, $cutoff);
            $unjobbed = $this->loadScopedUnjobbedRequests($shopIds, $cutoff);
            $turnaround = $this->computeTurnaroundAndSla($jobs);

            $grossRevenueQuery = Invoice::where('shop_id', $branch->id)->where('status', 'PAID');
            if ($cutoff !== null) {
                $grossRevenueQuery->whereRaw('COALESCE(paid_at, issued_at, created_at) >= ?', [$cutoff]);
            }
            $grossRevenue = round((float) $grossRevenueQuery->sum('subtotal_amount'), 2);

            $revQuery = ShopReview::where('repair_shop_id', $branch->id)->where('is_hidden', false);
            if ($cutoff !== null) {
                $revQuery->where('created_at', '>=', $cutoff);
            }
            $branchReviews = $revQuery->get(['rating']);
            if ($branchReviews->isNotEmpty()) {
                $avgRating = round((float) $branchReviews->avg('rating'), 2);
                $reviewCount = $branchReviews->count();
            } elseif ($period === 'all') {
                $avgRating = round((float) ($branch->rating ?? 0), 2);
                $reviewCount = (int) ($branch->review_count ?? 0);
            } else {
                $avgRating = 0.0;
                $reviewCount = 0;
            }

            $rows[] = [
                'shop_id' => (int) $branch->id,
                'name' => (string) $branch->name,
                'branch_tag' => $branch->display_branch_tag ?: ($branch->area ?: $branch->city ?: 'Main'),
                'city' => (string) ($branch->city ?? ''),
                'area' => (string) ($branch->area ?? ''),
                'total_bids' => $bidding['total_bids'],
                'accepted_bids' => $bidding['accepted_bids'],
                'win_rate_pct' => $bidding['win_rate_pct'],
                'total_orders' => $jobs->count() + $unjobbed->count(),
                'completed_orders' => $turnaround['completed_jobs'],
                'gross_revenue' => $grossRevenue,
                'net_allocated' => round((float) ($escrow['net_allocated'] ?? 0), 2),
                'counter_cash_commission_offset' => round((float) ($escrow['cod_commission_owed'] ?? 0), 2),
                'unsettled_balance' => round((float) ($escrow['unsettled_balance'] ?? 0), 2),
                'avg_turnaround_hours' => $turnaround['avg_turnaround_hours'],
                'avg_rating' => $avgRating,
                'review_count' => $reviewCount,
            ];
        }

        return $rows;
    }

    /**
     * Compute chronological earnings trend (including counter-cash offsets) + Services/Spare-Parts Demand & Popularity.
     */
    private function computeOverviewTrendAndCatalogMetrics(
        VendorProfile $vendorProfile,
        array $scopedShopIds,
        ?Carbon $cutoff,
        string $period
    ): array {
        $hasHiddenAt = Schema::hasColumn('financial_ledgers', 'hidden_at');

        $vendorLedgers = empty($scopedShopIds)
            ? collect()
            : FinancialLedger::whereIn('shop_id', $scopedShopIds)
                ->where('entry_type', 'VENDOR_EARNING')
                ->when($hasHiddenAt, fn ($q) => $q->whereNull('hidden_at'))
                ->when($cutoff !== null, fn ($q) => $q->whereRaw('COALESCE(effective_at, created_at) >= ?', [$cutoff]))
                ->get(['amount', 'effective_at', 'created_at']);

        $offsetLedgers = empty($scopedShopIds)
            ? collect()
            : FinancialLedger::whereIn('shop_id', $scopedShopIds)
                ->where('entry_type', 'ADJUSTMENT')
                ->where('direction', 'DEBIT')
                ->when($hasHiddenAt, fn ($q) => $q->whereNull('hidden_at'))
                ->where(function ($q) {
                    $q->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", ['%counter cash commission offset%'])
                        ->orWhereHas('payment', fn ($pq) => $pq->where('payment_method', 'CASH'));
                })
                ->when($cutoff !== null, fn ($q) => $q->whereRaw('COALESCE(effective_at, created_at) >= ?', [$cutoff]))
                ->get(['amount', 'effective_at', 'created_at']);

        $paidInvoices = empty($scopedShopIds)
            ? collect()
            : Invoice::whereIn('shop_id', $scopedShopIds)
                ->where('status', 'PAID')
                ->when($cutoff !== null, fn ($q) => $q->whereRaw('COALESCE(paid_at, issued_at, created_at) >= ?', [$cutoff]))
                ->get(['id', 'subtotal_amount', 'paid_at', 'issued_at', 'created_at']);

        $datedEarnings = $vendorLedgers->map(fn ($row) => [
            'date' => Carbon::parse($row->effective_at ?: $row->created_at ?: now()),
            'amount' => (float) $row->amount,
        ]);
        $datedOffsets = $offsetLedgers->map(fn ($row) => [
            'date' => Carbon::parse($row->effective_at ?: $row->created_at ?: now()),
            'amount' => (float) $row->amount,
        ]);
        $datedInvoices = $paidInvoices->map(fn ($inv) => [
            'date' => Carbon::parse($inv->paid_at ?: $inv->issued_at ?: $inv->created_at ?: now()),
            'amount' => (float) $inv->subtotal_amount,
        ]);

        $allDates = $datedEarnings->pluck('date')
            ->merge($datedInvoices->pluck('date'))
            ->merge($datedOffsets->pluck('date'));

        $nowEnd = now()->copy()->endOfDay();
        $defaultStart = match ($period) {
            '7d' => now()->copy()->startOfDay()->subDays(6),
            '30d' => now()->copy()->startOfDay()->subDays(29),
            '90d' => now()->copy()->startOfDay()->subDays(89),
            default => now()->copy()->subWeeks(5)->startOfWeek(),
        };

        $minDate = $allDates->isNotEmpty() ? $allDates->min()->copy()->startOfDay() : $defaultStart;
        if ($cutoff !== null) {
            $minDate = $cutoff->copy()->startOfDay();
        }
        $maxDate = $allDates->isNotEmpty() ? $allDates->max()->copy()->endOfDay() : $nowEnd;
        if ($maxDate->lt($nowEnd->copy()->startOfDay())) {
            $maxDate = $nowEnd;
        }

        $totalDays = max(1, (int) $minDate->diffInDays($maxDate) + 1);
        $buckets = [];

        if ($period === '7d' || $totalDays <= 10) {
            $dayCount = $period === '7d' ? min(10, max(7, $totalDays)) : min(10, max(5, $totalDays));
            $startDay = $maxDate->copy()->startOfDay()->subDays($dayCount - 1);
            if ($startDay->gt($minDate)) {
                $startDay = $minDate->copy()->startOfDay();
                $dayCount = min(10, max(5, (int) $startDay->diffInDays($maxDate) + 1));
            }
            $granularityLabel = 'Daily';
            for ($i = 0; $i < $dayCount; $i++) {
                $dStart = $startDay->copy()->addDays($i)->startOfDay();
                $buckets[] = [
                    'label' => $dStart->format('d M'),
                    'start' => $dStart,
                    'end' => $dStart->copy()->endOfDay(),
                    'earning' => 0.0,
                    'orders' => 0,
                    'counter_cash_offset' => 0.0,
                ];
            }
        } else {
            $bucketCount = match ($period) {
                '30d' => 6,
                '90d' => 10,
                default => min(10, max(5, (int) ceil($totalDays / 7))),
            };
            $granularityLabel = ($totalDays <= 70 && $period !== '30d' && $period !== '90d') ? 'Weekly' : 'Multi-Day';

            $baseSpan = intdiv($totalDays, $bucketCount);
            $remainder = $totalDays % $bucketCount;
            $cursor = $minDate->copy()->startOfDay();

            for ($i = 0; $i < $bucketCount; $i++) {
                $daysInBucket = max(1, $baseSpan + ($i < $remainder ? 1 : 0));
                $bStart = $cursor->copy()->startOfDay();
                $bEnd = ($i === $bucketCount - 1)
                    ? $maxDate->copy()->endOfDay()
                    : $bStart->copy()->addDays($daysInBucket - 1)->endOfDay();

                $buckets[] = [
                    'label' => $bStart->format('d M'),
                    'start' => $bStart,
                    'end' => $bEnd,
                    'earning' => 0.0,
                    'orders' => 0,
                    'counter_cash_offset' => 0.0,
                ];

                $cursor = $bEnd->copy()->addSecond()->startOfDay();
            }
        }

        foreach ($datedEarnings as $e) {
            foreach ($buckets as $bi => $b) {
                if ($e['date']->betweenIncluded($b['start'], $b['end'])) {
                    $buckets[$bi]['earning'] = round($buckets[$bi]['earning'] + $e['amount'], 2);
                    break;
                }
            }
        }
        foreach ($datedOffsets as $off) {
            foreach ($buckets as $bi => $b) {
                if ($off['date']->betweenIncluded($b['start'], $b['end'])) {
                    $buckets[$bi]['counter_cash_offset'] = round($buckets[$bi]['counter_cash_offset'] + $off['amount'], 2);
                    break;
                }
            }
        }
        foreach ($datedInvoices as $inv) {
            foreach ($buckets as $bi => $b) {
                if ($inv['date']->betweenIncluded($b['start'], $b['end'])) {
                    $buckets[$bi]['orders']++;
                    break;
                }
            }
        }
        if ($datedEarnings->isEmpty() && $datedInvoices->isNotEmpty()) {
            foreach ($datedInvoices as $inv) {
                foreach ($buckets as $bi => $b) {
                    if ($inv['date']->betweenIncluded($b['start'], $b['end'])) {
                        $buckets[$bi]['earning'] = round($buckets[$bi]['earning'] + $inv['amount'], 2);
                        break;
                    }
                }
            }
        }

        $svgW = 640;
        $svgH = 170;
        $padX = 34;
        $padTop = 18;
        $padBottom = 24;
        $plotH = $svgH - $padTop - $padBottom;
        $plotW = $svgW - (2 * $padX);
        $maxEarning = max(100.0, ...array_map(fn ($b) => (float) $b['earning'], $buckets));
        $ptCount = max(1, count($buckets));

        $svgPts = [];
        $seriesPoints = [];
        foreach ($buckets as $idx => $b) {
            $x = $ptCount > 1 ? round($padX + ($idx * ($plotW / ($ptCount - 1))), 1) : round($svgW / 2, 1);
            $y = round($padTop + $plotH - (($b['earning'] / $maxEarning) * $plotH), 1);
            $svgPts[] = "{$x},{$y}";
            $seriesPoints[] = [
                'label' => $b['label'],
                'earning' => round($b['earning'], 2),
                'orders' => (int) $b['orders'],
                'counter_cash_offset' => round($b['counter_cash_offset'], 2),
                'x' => $x,
                'y' => $y,
            ];
        }
        $firstX = $seriesPoints[0]['x'] ?? $padX;
        $lastX = $seriesPoints[count($seriesPoints) - 1]['x'] ?? ($svgW - $padX);
        $baseY = $padTop + $plotH;
        $areaPoints = "{$firstX},{$baseY} " . implode(' ', $svgPts) . " {$lastX},{$baseY}";

        $mid = max(1, (int) floor(count($seriesPoints) / 2));
        $firstHalf = array_slice($seriesPoints, 0, $mid);
        $secondHalf = array_slice($seriesPoints, $mid);
        $prevAvg = count($firstHalf) > 0 ? array_sum(array_column($firstHalf, 'earning')) / count($firstHalf) : 0.0;
        $recentAvg = count($secondHalf) > 0 ? array_sum(array_column($secondHalf, 'earning')) / count($secondHalf) : 0.0;
        $deltaPct = $prevAvg > 0.01
            ? round((($recentAvg - $prevAvg) / $prevAvg) * 100, 1)
            : ($recentAvg > 0 ? 100.0 : 0.0);
        $direction = $deltaPct > 1.0 ? 'UP' : ($deltaPct < -1.0 ? 'DOWN' : 'STEADY');
        $trendLabel = $direction === 'UP' ? 'Going Up ▲' : ($direction === 'DOWN' ? 'Going Down ▼' : 'Steady ●');

        // 2. Reviews & Paid Line Items for Demand / Popularity Ranking
        $reviews = empty($scopedShopIds)
            ? collect()
            : ShopReview::with('repairRequest:id,title,issue_category,device_type')
                ->whereIn('repair_shop_id', $scopedShopIds)
                ->where('is_hidden', false)
                ->when($cutoff !== null, fn ($q) => $q->where('created_at', '>=', $cutoff))
                ->get(['id', 'repair_shop_id', 'repair_request_id', 'rating', 'service_provided', 'review_comment']);

        $paidLineItems = empty($scopedShopIds)
            ? collect()
            : InvoiceLineItem::whereHas('invoice', function ($iq) use ($scopedShopIds, $cutoff) {
                $iq->whereIn('shop_id', $scopedShopIds)->where('status', 'PAID');
                if ($cutoff !== null) {
                    $iq->whereRaw('COALESCE(paid_at, issued_at, created_at) >= ?', [$cutoff]);
                }
            })->get(['invoice_id', 'shop_service_id', 'title', 'description', 'quantity', 'total_price']);

        $completedRequests = empty($scopedShopIds)
            ? collect()
            : RepairRequest::whereIn('requested_shop_id', $scopedShopIds)
                ->where('status', 'COMPLETED')
                ->when($cutoff !== null, fn ($q) => $q->where('created_at', '>=', $cutoff))
                ->get(['id', 'title', 'issue_category', 'device_type', 'quoted_final_amount']);

        $matchesItem = function (string $needleText, string $targetTitle, ?string $targetCategory = null): bool {
            $hay = strtolower(trim($needleText));
            $tgt = strtolower(trim($targetTitle));
            $cat = strtolower(trim((string) $targetCategory));
            if ($hay === '' || $tgt === '') {
                return false;
            }
            if (str_contains($hay, $tgt) || str_contains($tgt, $hay)) {
                return true;
            }
            $families = [
                ['display', 'screen', 'oled', 'amoled', 'lcd', 'glass', 'digitizer', 'backlight'],
                ['battery', 'power', 'cell'],
                ['keyboard', 'keycap', 'backlit'],
                ['motherboard', 'logic', 'pmic', 'ic', 'mosfet', 'bga', 'board', 'short'],
                ['fan', 'cooling', 'thermal', 'overheating', 'repaste', 'heatsink'],
                ['charging', 'port', 'usb-c', 'type-c', 'lightning', 'tristar', 'charger', 'magsafe'],
                ['ssd', 'nvme', 'storage', 'ram', 'memory'],
                ['water', 'liquid', 'spill', 'ultrasonic', 'corrosion'],
                ['solder', 'soldering', 'flux'],
                ['hinge', 'ribbon', 'trackpad', 'touchpad', 'speaker'],
            ];
            foreach ($families as $fam) {
                $inHay = false;
                $inTgt = false;
                foreach ($fam as $kw) {
                    if (str_contains($hay, $kw)) {
                        $inHay = true;
                    }
                    if (str_contains($tgt, $kw) || ($cat !== '' && str_contains($cat, $kw))) {
                        $inTgt = true;
                    }
                }
                if ($inHay && $inTgt) {
                    return true;
                }
            }
            return false;
        };

        $shopServices = empty($scopedShopIds)
            ? collect()
            : ShopService::with('shop:id,name,branch_name')
                ->whereIn('shop_id', $scopedShopIds)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get();

        $svcStatsById = [];
        foreach ($paidLineItems as $li) {
            if ($li->shop_service_id) {
                $sid = (int) $li->shop_service_id;
                if (!isset($svcStatsById[$sid])) {
                    $svcStatsById[$sid] = ['invoices' => [], 'revenue' => 0.0];
                }
                $svcStatsById[$sid]['invoices'][(int) $li->invoice_id] = max(
                    $svcStatsById[$sid]['invoices'][(int) $li->invoice_id] ?? 0,
                    max(1, (int) $li->quantity)
                );
                $svcStatsById[$sid]['revenue'] = round($svcStatsById[$sid]['revenue'] + (float) $li->total_price, 2);
            }
        }

        $serviceMetrics = $shopServices->map(function (ShopService $svc) use ($svcStatsById, $completedRequests, $reviews, $matchesItem) {
            $stat = $svcStatsById[$svc->id] ?? null;
            $salesCount = $stat ? array_sum($stat['invoices']) : 0;
            $revenue = $stat ? (float) $stat['revenue'] : 0.0;

            if ($salesCount === 0 && $completedRequests->isNotEmpty()) {
                foreach ($completedRequests as $cr) {
                    if ($matchesItem((string) ($cr->title . ' ' . $cr->issue_category), (string) $svc->name, $svc->issue_category)) {
                        $salesCount++;
                        $revenue += (float) ($cr->quoted_final_amount ?? $svc->base_price ?? 0);
                    }
                }
            }

            $matchedRatings = [];
            foreach ($reviews as $rev) {
                $revText = trim(($rev->service_provided ?? '') . ' ' . ($rev->repairRequest?->title ?? '') . ' ' . ($rev->repairRequest?->issue_category ?? ''));
                if ($matchesItem($revText, (string) $svc->name, $svc->issue_category)) {
                    $matchedRatings[] = (int) $rev->rating;
                }
            }

            $reviewCount = count($matchedRatings);
            $avgRating = $reviewCount > 0 ? round(array_sum($matchedRatings) / $reviewCount, 2) : null;

            return [
                'id' => (int) $svc->id,
                'name' => $svc->name,
                'category' => $svc->issue_category ?: $svc->device_type ?: 'Repair Service',
                'price' => (float) ($svc->base_price ?? 0),
                'sales_count' => $salesCount,
                'revenue' => round($revenue, 2),
                'avg_rating' => $avgRating,
                'review_count' => $reviewCount,
            ];
        })->values();

        $reviewedServices = $serviceMetrics->filter(fn ($s) => $s['review_count'] > 0)->values();
        $popularSourceSvcs = $reviewedServices->isNotEmpty() ? $reviewedServices : $serviceMetrics;

        $servicesAnalytics = [
            'total_count' => $serviceMetrics->count(),
            'most_demanding' => $serviceMetrics->sort(function ($a, $b) {
                return ($b['sales_count'] <=> $a['sales_count'])
                    ?: ($b['revenue'] <=> $a['revenue'])
                    ?: ($b['price'] <=> $a['price']);
            })->take(3)->values()->all(),
            'least_demanding' => $serviceMetrics->sort(function ($a, $b) {
                return ($a['sales_count'] <=> $b['sales_count'])
                    ?: ($a['revenue'] <=> $b['revenue'])
                    ?: ($a['id'] <=> $b['id']);
            })->take(3)->values()->all(),
            'most_popular' => $popularSourceSvcs->sort(function ($a, $b) {
                return (($b['avg_rating'] ?? 0) <=> ($a['avg_rating'] ?? 0))
                    ?: ($b['review_count'] <=> $a['review_count'])
                    ?: ($b['sales_count'] <=> $a['sales_count']);
            })->take(3)->values()->all(),
            'least_popular' => $popularSourceSvcs->sort(function ($a, $b) {
                return (($a['avg_rating'] ?? 5.0) <=> ($b['avg_rating'] ?? 5.0))
                    ?: ($b['review_count'] <=> $a['review_count'])
                    ?: ($a['sales_count'] <=> $b['sales_count']);
            })->take(3)->values()->all(),
        ];

        $totalPartsCount = empty($scopedShopIds)
            ? 0
            : SparePartListing::whereIn('shop_id', $scopedShopIds)
                ->where('is_active', true)
                ->count();

        $sparePartColumns = [
            'id', 'shop_id', 'slug', 'title', 'part_category', 'brand',
            'base_price', 'normal_price', 'offer_enabled', 'offer_price',
            'offer_discount_pct', 'offer_starts_at', 'offer_ends_at',
            'sold_count', 'returned_count', 'stock_quantity',
        ];

        $preparedLineItems = [];
        foreach ($paidLineItems as $li) {
            $liTitle = strtolower(trim((string) $li->title));
            if ($liTitle === '') {
                continue;
            }
            $preparedLineItems[] = [
                'title' => $liTitle,
                'quantity' => (int) $li->quantity,
                'total_price' => (float) $li->total_price,
            ];
        }

        $keywordFamilies = [
            ['display', 'screen', 'oled', 'amoled', 'lcd', 'glass', 'digitizer', 'backlight'],
            ['battery', 'power', 'cell'],
            ['keyboard', 'keycap', 'backlit'],
            ['motherboard', 'logic', 'pmic', 'ic', 'mosfet', 'bga', 'board', 'short'],
            ['fan', 'cooling', 'thermal', 'overheating', 'repaste', 'heatsink'],
            ['charging', 'port', 'usb-c', 'type-c', 'lightning', 'tristar', 'charger', 'magsafe'],
            ['ssd', 'nvme', 'storage', 'ram', 'memory'],
            ['water', 'liquid', 'spill', 'ultrasonic', 'corrosion'],
            ['solder', 'soldering', 'flux'],
            ['hinge', 'ribbon', 'trackpad', 'touchpad', 'speaker'],
        ];

        $preparedPartReviews = [];
        $activeReviewFamilyIndices = [];
        foreach ($reviews as $rev) {
            $revText = strtolower(trim(($rev->service_provided ?? '') . ' ' . ($rev->review_comment ?? '') . ' ' . ($rev->repairRequest?->title ?? '')));
            if ($revText === '') {
                continue;
            }
            $revFamSet = [];
            foreach ($keywordFamilies as $fi => $fam) {
                foreach ($fam as $kw) {
                    if (str_contains($revText, $kw)) {
                        $revFamSet[$fi] = true;
                        $activeReviewFamilyIndices[$fi] = true;
                        break;
                    }
                }
            }
            $preparedPartReviews[] = [
                'text' => $revText,
                'rating' => (int) $rev->rating,
                'families' => $revFamSet,
            ];
        }
        $activeReviewFamilyList = array_keys($activeReviewFamilyIndices);

        if ($totalPartsCount === 0) {
            $spareParts = collect();
        } elseif ($totalPartsCount <= 250) {
            $spareParts = SparePartListing::whereIn('shop_id', $scopedShopIds)
                ->where('is_active', true)
                ->get($sparePartColumns);
        } else {
            $topSoldIds = SparePartListing::whereIn('shop_id', $scopedShopIds)
                ->where('is_active', true)
                ->orderByDesc('sold_count')
                ->orderBy('id')
                ->limit(40)
                ->pluck('id')
                ->all();

            $bottomSoldIds = SparePartListing::whereIn('shop_id', $scopedShopIds)
                ->where('is_active', true)
                ->orderBy('sold_count')
                ->orderBy('id')
                ->limit(40)
                ->pluck('id')
                ->all();

            $lowestIdFallback = SparePartListing::whereIn('shop_id', $scopedShopIds)
                ->where('is_active', true)
                ->orderBy('id')
                ->limit(20)
                ->pluck('id')
                ->all();

            $matchedPartIds = [];
            if (!empty($preparedLineItems) || !empty($preparedPartReviews)) {
                $liteParts = DB::table('spare_part_listings')
                    ->whereIn('shop_id', $scopedShopIds)
                    ->where('is_active', true)
                    ->get(['id', 'title', 'part_category']);

                foreach ($liteParts as $lp) {
                    $titleLower = strtolower(trim((string) ($lp->title ?? '')));
                    if ($titleLower === '') {
                        continue;
                    }

                    $isMatched = false;
                    foreach ($preparedLineItems as $li) {
                        if (str_contains($li['title'], $titleLower)) {
                            $isMatched = true;
                            break;
                        }
                    }

                    if (!$isMatched && !empty($preparedPartReviews)) {
                        $catLower = strtolower(trim((string) ($lp->part_category ?? '')));
                        $partFamHits = [];
                        foreach ($activeReviewFamilyList as $fi) {
                            foreach ($keywordFamilies[$fi] as $kw) {
                                if (str_contains($titleLower, $kw) || ($catLower !== '' && str_contains($catLower, $kw))) {
                                    $partFamHits[$fi] = true;
                                    break;
                                }
                            }
                        }

                        foreach ($preparedPartReviews as $pr) {
                            if (str_contains($pr['text'], $titleLower) || str_contains($titleLower, $pr['text'])) {
                                $isMatched = true;
                                break;
                            }
                            if (!empty($partFamHits)) {
                                foreach ($partFamHits as $fi => $_) {
                                    if (isset($pr['families'][$fi])) {
                                        $isMatched = true;
                                        break 2;
                                    }
                                }
                            }
                        }
                    }

                    if ($isMatched) {
                        $matchedPartIds[] = (int) $lp->id;
                    }
                }
            }

            $candidateIds = array_values(array_unique(array_merge(
                array_map('intval', $topSoldIds),
                array_map('intval', $bottomSoldIds),
                array_map('intval', $lowestIdFallback),
                $matchedPartIds
            )));

            $spareParts = empty($candidateIds)
                ? collect()
                : SparePartListing::whereIn('id', $candidateIds)
                    ->where('is_active', true)
                    ->get($sparePartColumns);
        }

        $partMetrics = $spareParts->map(function (SparePartListing $part) use ($preparedLineItems, $preparedPartReviews, $keywordFamilies, $cutoff) {
            $unitPrice = $part->effectiveBasePrice();
            $titleLower = strtolower(trim((string) $part->title));
            $catLower = strtolower(trim((string) ($part->part_category ?? '')));

            $invoiceQty = 0;
            $invoiceRevenue = 0.0;
            if ($titleLower !== '') {
                foreach ($preparedLineItems as $li) {
                    if (str_contains($li['title'], $titleLower)) {
                        $invoiceQty += $li['quantity'];
                        $invoiceRevenue += $li['total_price'];
                    }
                }
            }
            if ($cutoff !== null) {
                $salesCount = $invoiceQty;
                $revenue = round($invoiceRevenue, 2);
            } else {
                $salesCount = $invoiceQty > 0 ? $invoiceQty : (int) $part->sold_count;
                $revenue = $invoiceQty > 0 ? round($invoiceRevenue, 2) : round($salesCount * $unitPrice, 2);
            }

            $matchedRatings = [];
            if ($titleLower !== '' && !empty($preparedPartReviews)) {
                $partFamSet = [];
                foreach ($keywordFamilies as $fi => $fam) {
                    foreach ($fam as $kw) {
                        if (str_contains($titleLower, $kw) || ($catLower !== '' && str_contains($catLower, $kw))) {
                            $partFamSet[$fi] = true;
                            break;
                        }
                    }
                }

                foreach ($preparedPartReviews as $pr) {
                    $hit = str_contains($pr['text'], $titleLower) || str_contains($titleLower, $pr['text']);
                    if (!$hit && !empty($partFamSet)) {
                        foreach ($partFamSet as $fi => $_) {
                            if (isset($pr['families'][$fi])) {
                                $hit = true;
                                break;
                            }
                        }
                    }
                    if ($hit) {
                        $matchedRatings[] = $pr['rating'];
                    }
                }
            }
            $reviewCount = count($matchedRatings);
            $avgRating = $reviewCount > 0 ? round(array_sum($matchedRatings) / $reviewCount, 2) : null;

            return [
                'id' => (int) $part->id,
                'slug' => $part->slug,
                'title' => $part->title,
                'category' => $part->part_category,
                'brand' => $part->brand,
                'price' => $unitPrice,
                'stock_quantity' => (int) $part->stock_quantity,
                'sales_count' => $salesCount,
                'returned_count' => (int) ($part->returned_count ?? 0),
                'revenue' => $revenue,
                'avg_rating' => $avgRating,
                'review_count' => $reviewCount,
            ];
        })->values();

        $reviewedParts = $partMetrics->filter(fn ($p) => $p['review_count'] > 0)->values();
        $popularSourceParts = $reviewedParts->isNotEmpty() ? $reviewedParts : $partMetrics;

        $partsAnalytics = [
            'total_count' => $totalPartsCount,
            'most_demanding' => $partMetrics->sort(function ($a, $b) {
                return ($b['sales_count'] <=> $a['sales_count'])
                    ?: ($b['revenue'] <=> $a['revenue']);
            })->take(3)->values()->all(),
            'least_demanding' => $partMetrics->sort(function ($a, $b) {
                return ($a['sales_count'] <=> $b['sales_count'])
                    ?: ($a['revenue'] <=> $b['revenue'])
                    ?: ($a['id'] <=> $b['id']);
            })->take(3)->values()->all(),
            'most_popular' => $popularSourceParts->sort(function ($a, $b) {
                return (($b['avg_rating'] ?? 0) <=> ($a['avg_rating'] ?? 0))
                    ?: ($b['review_count'] <=> $a['review_count'])
                    ?: ($b['sales_count'] <=> $a['sales_count']);
            })->take(3)->values()->all(),
            'least_popular' => $popularSourceParts->sort(function ($a, $b) {
                return (($a['avg_rating'] ?? 5.0) <=> ($b['avg_rating'] ?? 5.0))
                    ?: ($b['review_count'] <=> $a['review_count'])
                    ?: ($a['sales_count'] <=> $b['sales_count']);
            })->take(3)->values()->all(),
        ];

        return [
            'earnings_trend' => [
                'granularity' => $granularityLabel,
                'direction' => $direction,
                'trend_label' => $trendLabel,
                'rate_delta_pct' => $deltaPct,
                'total_earning' => round(array_sum(array_column($seriesPoints, 'earning')), 2),
                'total_orders' => array_sum(array_column($seriesPoints, 'orders')),
                'total_counter_cash_offset' => round(array_sum(array_column($seriesPoints, 'counter_cash_offset')), 2),
                'svg_width' => $svgW,
                'svg_height' => $svgH,
                'polyline_earning' => implode(' ', $svgPts),
                'area_earning' => $areaPoints,
                'points' => $seriesPoints,
            ],
            'services' => $servicesAnalytics,
            'spare_parts' => $partsAnalytics,
        ];
    }

    /**
     * Format analytics payload into CSV rows with spreadsheet formula-injection sanitization.
     *
     * @return array<int, array<int, string>>
     */
    public function buildCsvRows(array $analytics): array
    {
        $rows = [];
        $scope = $analytics['scope'] ?? [];
        $bidding = $analytics['bidding'] ?? [];
        $fin = $analytics['financials'] ?? [];
        $escrow = $fin['lifetime_escrow'] ?? [];
        $sla = $analytics['turnaround_sla'] ?? [];
        $ratings = $analytics['ratings'] ?? [];
        $starDist = $ratings['star_distribution'] ?? [];

        $addRow = static function (array $cells) use (&$rows): void {
            $rows[] = array_map([self::class, 'sanitizeCsvCell'], $cells);
        };

        $addRow(['Section', 'Metric / Label', 'Value 1', 'Value 2', 'Value 3', 'Value 4', 'Value 5', 'Value 6']);
        $addRow(['Vendor Overview', 'Brand / Shop Name', $analytics['shop_name'] ?? '']);
        $addRow([
            'Vendor Overview',
            'Scope & Period',
            'Mode: ' . ($scope['mode'] ?? 'single_shop'),
            'Selected Shop ID: ' . ($scope['selected_shop_id'] ?? 'all'),
            'Branches: ' . ($scope['branch_count'] ?? 0),
            'Period: ' . ($scope['period'] ?? 'all'),
        ]);

        // Bidding & Win Rate KPIs
        $addRow(['KPI Summary', 'Total Bids Submitted', (string) ($bidding['total_bids'] ?? 0)]);
        $addRow(['KPI Summary', 'Accepted Bids', (string) ($bidding['accepted_bids'] ?? 0)]);
        $addRow(['KPI Summary', 'Active Bids', (string) ($bidding['active_bids'] ?? 0)]);
        $addRow(['KPI Summary', 'Declined Bids', (string) ($bidding['declined_bids'] ?? 0)]);
        $addRow(['KPI Summary', 'Withdrawn Bids', (string) ($bidding['withdrawn_bids'] ?? 0)]);
        $addRow(['KPI Summary', 'Bidding Win Rate (%)', number_format((float) ($bidding['win_rate_pct'] ?? 0), 2)]);

        // Period Financials & Counter-Cash Offsets
        $addRow(['Period Financials', 'Platform Commission Rate (%)', number_format((float) ($fin['commission_rate_pct'] ?? 0), 2)]);
        $addRow(['Period Financials', 'Period Revenue (BDT)', number_format((float) ($fin['period_revenue'] ?? 0), 2, '.', '')]);
        $addRow(['Period Financials', 'Period Counter-Cash Gross (BDT)', number_format((float) ($fin['period_counter_cash_gross'] ?? 0), 2, '.', '')]);
        $addRow(['Period Financials', 'Period Counter-Cash Commission Offset (BDT)', number_format((float) ($fin['period_counter_cash_commission_offset'] ?? 0), 2, '.', '')]);
        $addRow(['Period Financials', 'Period Refund Clawback (BDT)', number_format((float) ($fin['period_refund_clawback'] ?? 0), 2, '.', '')]);
        $addRow(['Period Financials', 'Period Net Earnings After Offsets (BDT)', number_format((float) ($fin['period_net_earnings_after_offsets'] ?? 0), 2, '.', '')]);

        // Lifetime Escrow Ledger
        $addRow(['Lifetime Escrow', 'Gross Inflow (BDT)', number_format((float) ($escrow['gross_inflow'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Net Allocated (BDT)', number_format((float) ($escrow['net_allocated'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Counter-Cash Commission Offset (BDT)', number_format((float) ($escrow['counter_cash_commission_offset'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Commission Deducted (BDT)', number_format((float) ($escrow['commission_deducted'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Paid Out (BDT)', number_format((float) ($escrow['paid_out'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Pending Requested (BDT)', number_format((float) ($escrow['pending_requested'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Unsettled Balance (BDT)', number_format((float) ($escrow['unsettled_balance'] ?? 0), 2, '.', '')]);
        $addRow(['Lifetime Escrow', 'Available To Request (BDT)', number_format((float) ($escrow['available_to_request'] ?? 0), 2, '.', '')]);

        // Turnaround & SLA
        $addRow(['Turnaround & SLA', 'Completed Jobs', (string) ($sla['completed_jobs'] ?? 0)]);
        $addRow(['Turnaround & SLA', 'Active Jobs', (string) ($sla['active_jobs'] ?? 0)]);
        $addRow(['Turnaround & SLA', 'Avg Turnaround Hours', number_format((float) ($sla['avg_turnaround_hours'] ?? 0), 2)]);
        $addRow(['Turnaround & SLA', 'Avg Turnaround Days', number_format((float) ($sla['avg_turnaround_days'] ?? 0), 2)]);
        $addRow(['Turnaround & SLA', 'SLA Evaluated Jobs', (string) ($sla['sla_evaluated_jobs'] ?? 0)]);
        $addRow(['Turnaround & SLA', 'SLA On-Time Jobs', (string) ($sla['sla_on_time_jobs'] ?? 0)]);
        $addRow([
            'Turnaround & SLA',
            'SLA Compliance (%)',
            $sla['sla_compliance_pct'] !== null ? number_format((float) $sla['sla_compliance_pct'], 2) : 'N/A',
        ]);

        // Ratings
        $addRow([
            'Ratings',
            'Average Rating & Total Reviews',
            number_format((float) ($ratings['average_rating'] ?? 0), 2),
            (string) ($ratings['total_reviews'] ?? 0),
        ]);
        $addRow([
            'Ratings',
            'Star Distribution (5->1)',
            '5★: ' . ($starDist['5'] ?? $starDist[5] ?? 0),
            '4★: ' . ($starDist['4'] ?? $starDist[4] ?? 0),
            '3★: ' . ($starDist['3'] ?? $starDist[3] ?? 0),
            '2★: ' . ($starDist['2'] ?? $starDist[2] ?? 0),
            '1★: ' . ($starDist['1'] ?? $starDist[1] ?? 0),
        ]);

        // Order Archetypes
        $addRow(['Order Archetypes', 'Archetype', 'Label', 'Total Orders', 'Completed', 'Active', 'Revenue (BDT)', 'Share (%)']);
        foreach ($analytics['archetype_breakdown'] ?? [] as $arch) {
            $addRow([
                'Order Archetypes',
                $arch['archetype'] ?? '',
                $arch['label'] ?? '',
                (string) ($arch['total_orders'] ?? 0),
                (string) ($arch['completed_orders'] ?? 0),
                (string) ($arch['active_orders'] ?? 0),
                number_format((float) ($arch['revenue'] ?? 0), 2, '.', ''),
                number_format((float) ($arch['share_pct'] ?? 0), 2, '.', ''),
            ]);
        }

        // Branch Rollup
        $addRow([
            'Branch Rollup',
            'Shop ID / Branch',
            'City / Area',
            'Bids (Accepted/Total)',
            'Win Rate (%)',
            'Orders (Done/Total)',
            'Gross Revenue (BDT)',
            'Counter-Cash Offset / Unsettled (BDT)',
        ]);
        foreach ($analytics['branch_rollup'] ?? [] as $br) {
            $addRow([
                'Branch Rollup',
                '#' . ($br['shop_id'] ?? '') . ' ' . ($br['name'] ?? '') . ' [' . ($br['branch_tag'] ?? '') . ']',
                trim(($br['area'] ?? '') . ', ' . ($br['city'] ?? ''), ', '),
                ($br['accepted_bids'] ?? 0) . '/' . ($br['total_bids'] ?? 0),
                number_format((float) ($br['win_rate_pct'] ?? 0), 2, '.', ''),
                ($br['completed_orders'] ?? 0) . '/' . ($br['total_orders'] ?? 0),
                number_format((float) ($br['gross_revenue'] ?? 0), 2, '.', ''),
                number_format((float) ($br['counter_cash_commission_offset'] ?? 0), 2, '.', '') . ' / ' . number_format((float) ($br['unsettled_balance'] ?? 0), 2, '.', ''),
            ]);
        }

        return $rows;
    }

    /**
     * Neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`) by prefixing `'`.
     */
    public static function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }

        $firstChar = $str[0];
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }

        return $str;
    }
}
