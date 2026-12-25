<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairShop;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use App\Support\BdTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * FEATURE R16: Platform Financial Summary & Double-Entry Ledger
 * ============================================================================
 * Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
 * Commit by Nawshad: 4742c9c (feat(R16): implement platform financial summary
 *                    and double-entry ledger)
 * Merged with Original Meramot Financial Business Intelligence (`AdminFinancePage`):
 *   - Farhan Tanvir [Student ID: 22299179]
 *   - Fixed PostgreSQL `BIGINT` text search (`CAST(id AS TEXT) ILIKE`)
 *   - Added Revenue Trends & Fund Distribution analytics breakdown
 *   - Added interactive Manual Settlement & Batch Auto-Settlement actions
 * View Rendered (relocated to root `frontend/views/`):
 *   - frontend/views/admin/financial-overview.blade.php
 * ============================================================================
 */
class AdminLedgerController extends Controller
{
    /* ------------------------------------------------------------------------
     * BLOCK 1: Platform Financial Summary & Immutable Double-Entry Audit Ledger
     * Original Author: Md. Nawshad Zaman Khan [23301622] (Commit 4742c9c)
     * Enhanced with PostgreSQL-safe search & Original Meramot BI metrics
     * Route: GET /admin/financial-overview
     * ------------------------------------------------------------------------ */
    public function index(Request $request)
    {
        // 1. Consolidate Treasury Cash Flows & Sub-Ledger Rollups into 1 grouped query
        $cashInflowTypes  = ['CUSTOMER_PAYMENT', 'DELIVERY_FEE'];
        $cashOutflowTypes = ['VENDOR_PAYOUT', 'DELIVERY_PAYOUT', 'REFUND'];

        $ledgerAgg = FinancialLedger::select(
            'entry_type',
            'direction',
            DB::raw('COUNT(*) as entry_count'),
            DB::raw('SUM(amount) as total_amount')
        )
            ->groupBy('entry_type', 'direction')
            ->get();

        $totalCredits = 0.0;
        $totalDebits = 0.0;
        $grossCommissionEarned = 0.0;
        $commissionReversals = 0.0;
        $totalCustomerInflow = 0.0;
        $totalDeliveryFees = 0.0;
        $totalVendorDisbursed = 0.0;
        $totalVendorAllocated = 0.0;
        $totalRiderDisbursed = 0.0;
        $totalRefunds = 0.0;
        $distByType = [];

        foreach ($ledgerAgg as $agg) {
            $type = (string) $agg->entry_type;
            $dir = strtoupper((string) $agg->direction);
            $amt = (float) $agg->total_amount;
            $cnt = (int) $agg->entry_count;

            if ($dir === 'CREDIT' && (in_array($type, $cashInflowTypes, true) || $type === 'ADJUSTMENT')) {
                $totalCredits += $amt;
            }
            if ($dir === 'DEBIT' && (in_array($type, $cashOutflowTypes, true) || $type === 'ADJUSTMENT')) {
                $totalDebits += $amt;
            }

            match ($type) {
                'PLATFORM_COMMISSION' => $dir === 'DEBIT' ? ($commissionReversals += $amt) : ($grossCommissionEarned += $amt),
                'CUSTOMER_PAYMENT' => $totalCustomerInflow += $amt,
                'DELIVERY_FEE' => $dir === 'CREDIT' ? ($totalDeliveryFees += $amt) : null,
                'VENDOR_PAYOUT' => $totalVendorDisbursed += $amt,
                'VENDOR_EARNING' => $totalVendorAllocated += $amt,
                'DELIVERY_PAYOUT' => $totalRiderDisbursed += $amt,
                'REFUND' => $totalRefunds += $amt,
                default => null,
            };

            if (!isset($distByType[$type])) {
                $distByType[$type] = ['entry_type' => $type, 'entry_count' => 0, 'total_amount' => 0.0];
            }
            $distByType[$type]['entry_count'] += $cnt;
            $distByType[$type]['total_amount'] += $amt;
        }

        // Actual Cash Treasury Balance held by Platform (Commission Reserve + Unsettled Vendor Escrow + Delivery Float)
        $netPlatformBalance = round($totalCredits - $totalDebits, 2);

        // Compute exact net commission & vendor clawbacks across dynamic 5%–10% shop rates
        $refundClawbackSummary  = self::computeRefundAccountingSummary();
        $refundCommissionOffset = $commissionReversals > 0
            ? max($commissionReversals, $refundClawbackSummary['commission_offset'])
            : $refundClawbackSummary['commission_offset'];
        $totalCommissionRevenue = max(0, round($grossCommissionEarned - $refundCommissionOffset, 2));

        // Vendor Escrow Payable = Net Allocated Earnings (100% listed prices minus refund clawbacks) minus Disbursed Payouts
        $refundVendorClawback   = $refundClawbackSummary['vendor_clawback'];
        $netVendorPayable       = max(0, round($totalVendorAllocated - $refundVendorClawback, 2));
        $pendingEscrowReserve   = max(0, round($netVendorPayable - $totalVendorDisbursed, 2));

        // Open settlements count (shops with positive unsettled vendor escrow balances)
        $pendingSettlementCount = self::countUnsettledShops();

        // Platform Income Trend & Best Performing Workshops
        $biMetrics = self::buildShopPerformanceAndIncomeMetrics();

        // Fund Distribution breakdown by entry_type
        $rawDistribution = collect($distByType)
            ->sortByDesc('total_amount')
            ->values();

        $maxDistAmount = max(1.0, (float) ($rawDistribution->max('total_amount') ?? 1));
        $fundDistribution = $rawDistribution->map(function ($row) use ($maxDistAmount) {
            return [
                'type' => $row['entry_type'],
                'label' => FinancialLedger::ENTRY_TYPES[$row['entry_type']] ?? $row['entry_type'],
                'count' => (int) $row['entry_count'],
                'amount' => (float) $row['total_amount'],
                'share_pct' => round(((float) $row['total_amount'] / $maxDistAmount) * 100, 1),
            ];
        });

        // 3. Filterable Query for Ledger Journal Table (Nawshad — Commit 4742c9c, fixed for PostgreSQL)
        $hasHiddenAtCol = self::hasLedgerColumnCached('financial_ledgers', 'hidden_at');
        $query = FinancialLedger::with(['shop:id,name', 'payment:id,payer_phone,payment_method,transaction_reference'])
            ->when($hasHiddenAtCol, fn ($q) => $q->whereNull('hidden_at'))
            ->orderBy('id', 'asc');

        $colEntryId = ltrim(trim((string) $request->query('col_entry_id', '')), '#');
        $colDate = trim((string) $request->query('col_date', ''));
        $colShop = trim((string) $request->query('col_shop', ''));
        $colDescription = trim((string) $request->query('col_description', ''));
        $entryTypes = array_values(array_filter(array_map('strval', (array) $request->query('entry_types', []))));
        $shopIds = array_values(array_filter(array_map('strval', (array) $request->query('shop_ids', []))));
        $directions = array_values(array_filter(array_map(fn ($v) => strtoupper(trim((string) $v)), (array) $request->query('directions', []))));

        if ($request->filled('entry_type') && !in_array((string) $request->entry_type, $entryTypes, true)) {
            $entryTypes[] = (string) $request->entry_type;
        }
        if ($request->filled('direction') && !in_array(strtoupper((string) $request->direction), $directions, true)) {
            $directions[] = strtoupper((string) $request->direction);
        }
        if ($request->filled('shop_id') && !in_array((string) $request->shop_id, $shopIds, true)) {
            $shopIds[] = (string) $request->shop_id;
        }

        if ($entryTypes !== []) {
            $query->where(function ($outer) use ($entryTypes) {
                foreach ($entryTypes as $et) {
                    if ($et === 'ADJUSTMENT') {
                        $outer->orWhere(function ($q) {
                            $q->where('entry_type', 'ADJUSTMENT')
                              ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ?", ['%[manual settlement]%'])
                              ->orWhere(function ($mq) {
                                  $mq->whereNull('payment_id')
                                     ->whereNull('invoice_id')
                                     ->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", ['%customer settlement payment received for repair order%']);
                              });
                        });
                    } else {
                        $outer->orWhere('entry_type', $et);
                    }
                }
            });
        }

        if ($directions !== []) {
            $query->whereIn('direction', $directions);
        }

        if ($shopIds !== []) {
            $hasPlatformCore = in_array('__null__', $shopIds, true);
            $numericShopIds = array_values(array_filter($shopIds, fn ($id) => ctype_digit((string) $id)));
            $query->where(function ($q) use ($hasPlatformCore, $numericShopIds) {
                if ($hasPlatformCore) {
                    $q->orWhereNull('shop_id');
                }
                if ($numericShopIds !== []) {
                    $q->orWhereIn('shop_id', $numericShopIds);
                }
            });
        }

        if ($colEntryId !== '') {
            $query->whereRaw('CAST(id AS TEXT) LIKE ?', ['%' . ltrim($colEntryId, '0') . '%']);
        }

        if ($colDate !== '') {
            $dateNeedle = '%' . strtolower($colDate) . '%';
            $query->whereRaw("LOWER(COALESCE(CAST(created_at AS TEXT), '')) LIKE ?", [$dateNeedle]);
        }

        if ($colShop !== '') {
            $shopNeedle = '%' . strtolower($colShop) . '%';
            $query->where(function ($q) use ($shopNeedle) {
                $q->whereHas('shop', fn ($sq) => $sq->whereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$shopNeedle]));
                if (str_contains('platform core', trim(strtolower($colShop), '%')) || str_contains($shopNeedle, 'platform')) {
                    $q->orWhereNull('shop_id');
                }
            });
        }

        $hasPayerPhone = self::hasLedgerColumnCached('payment_transactions', 'payer_phone');

        if ($colDescription !== '') {
            $descNeedle = '%' . strtolower($colDescription) . '%';
            $query->where(function ($q) use ($descNeedle, $hasPayerPhone) {
                $q->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", [$descNeedle]);
                if ($hasPayerPhone) {
                    $q->orWhereHas('payment', function ($pq) use ($descNeedle) {
                        $pq->whereRaw("LOWER(COALESCE(payer_phone, '')) LIKE ?", [$descNeedle]);
                    });
                }
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $needle = '%' . strtolower($search) . '%';
            $query->where(function ($q) use ($needle, $hasPayerPhone) {
                $q->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", [$needle])
                  ->orWhereRaw("LOWER(COALESCE(entry_type, '')) LIKE ?", [$needle])
                  ->orWhereRaw('CAST(id AS TEXT) LIKE ?', [$needle])
                  ->orWhereHas('shop', function ($sq) use ($needle) {
                      $sq->whereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$needle]);
                  });
                if ($hasPayerPhone) {
                    $q->orWhereHas('payment', function ($pq) use ($needle) {
                        $pq->whereRaw("LOWER(COALESCE(payer_phone, '')) LIKE ?", [$needle]);
                    });
                }
            });
        }

        // Fetch all ordered ascending to compute exact sequential Treasury Cash running balance.
        // Internal sub-ledger allocations (PLATFORM_COMMISSION, VENDOR_EARNING) partition existing
        // cash rather than moving cash in/out of the platform treasury.
        $allEntries = $query->get();

        $allocationTypes = ['PLATFORM_COMMISSION', 'VENDOR_EARNING'];
        $runningBalance = 0.0;
        foreach ($allEntries as $entry) {
            $isAllocation = in_array($entry->entry_type, $allocationTypes, true);
            $entry->is_allocation = $isAllocation;
            $entry->is_deletable_manual_audit = self::isManualAdjustedAudit($entry);

            if (!$isAllocation) {
                if ($entry->direction === 'CREDIT') {
                    $runningBalance += (float) $entry->amount;
                } else {
                    $runningBalance -= (float) $entry->amount;
                }
            }
            $entry->running_balance = round($runningBalance, 2);
        }

        // Paginate manually from the sequential collection (display latest first unless sorted)
        $sortCol = (string) $request->query('sort_col', '');
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $ordered = $allEntries->reverse();
        if ($sortCol !== '') {
            $ordered = $ordered->sortBy(function ($entry) use ($sortCol) {
                return match ($sortCol) {
                    'entry_id' => (int) $entry->id,
                    'date' => optional($entry->effective_at ?? $entry->created_at)?->timestamp ?? 0,
                    'entry_type' => strtolower((string) (\App\Models\FinancialLedger::ENTRY_TYPES[$entry->entry_type] ?? $entry->entry_type)),
                    'shop' => strtolower((string) ($entry->shop->name ?? 'platform core')),
                    'direction' => !empty($entry->is_allocation) ? 'alloc' : strtolower((string) $entry->direction),
                    'amount' => (float) $entry->amount,
                    'running_balance' => (float) $entry->running_balance,
                    default => (int) $entry->id,
                };
            }, SORT_REGULAR, $sortDir === 'desc');
        }

        $page = (int) $request->get('page', 1);
        $perPage = 15;
        $paginatedEntries = new \Illuminate\Pagination\LengthAwarePaginator(
            $ordered->forPage($page, $perPage)->values(),
            $ordered->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $shops = RepairShop::select('id', 'name')->orderBy('name')->get();

        $ledgerFilterOptions = [
            'entry_types' => collect(FinancialLedger::ENTRY_TYPES)
                ->map(fn ($lbl, $key) => ['value' => $key, 'label' => $lbl])
                ->values()
                ->all(),
            'directions' => [
                ['value' => 'CREDIT', 'label' => 'CREDIT'],
                ['value' => 'DEBIT', 'label' => 'DEBIT'],
            ],
            'shops' => collect([['value' => '__null__', 'label' => 'Platform Core']])
                ->merge($shops->map(fn ($s) => ['value' => (string) $s->id, 'label' => $s->name]))
                ->values()
                ->all(),
        ];

        $activeLedgerFilters = [
            'col_entry_id' => $colEntryId,
            'col_date' => $colDate,
            'col_shop' => $colShop,
            'col_description' => $colDescription,
            'entry_types' => $entryTypes,
            'shop_ids' => $shopIds,
            'directions' => $directions,
        ];

        // Pending post-settlement disputes / orders eligible for Admin Refund
        $pendingRefundDisputes = DB::table('dispute_cases as dc')
            ->join('payment_transactions as pt', 'pt.id', '=', 'dc.payment_id')
            ->join('repair_requests as rr', 'rr.id', '=', 'dc.repair_request_id')
            ->join('users as cu', 'cu.id', '=', 'dc.opened_by_id')
            ->leftJoin('invoices as inv', 'inv.id', '=', 'pt.invoice_id')
            ->leftJoin('repair_shops as rs', 'rs.id', '=', 'inv.shop_id')
            ->whereIn('dc.status', ['OPEN', 'INVESTIGATING', 'WAITING_EVIDENCE', 'WAITING_RESPONSE'])
            ->where('pt.status', 'PAID')
            ->select(
                'dc.id as dispute_id',
                'dc.status as dispute_status',
                'dc.resolution as dispute_reason',
                'pt.id as payment_id',
                'pt.amount as paid_amount',
                'pt.payment_method',
                'pt.transaction_reference',
                'rr.title as order_title',
                'cu.name as customer_name',
                'rs.id as shop_id',
                'rs.name as shop_name'
            )
            ->orderByDesc('dc.id')
            ->get();

        $settledPayments = DB::table('payment_transactions as pt')
            ->leftJoin('users as u', 'u.id', '=', 'pt.user_id')
            ->leftJoin('invoices as inv', 'inv.id', '=', 'pt.invoice_id')
            ->leftJoin('repair_shops as rs', 'rs.id', '=', 'inv.shop_id')
            ->where('pt.status', 'PAID')
            ->select(
                'pt.id',
                'pt.amount',
                'pt.payment_method',
                'pt.transaction_reference',
                'pt.paid_at',
                'u.name as customer_name',
                'rs.id as shop_id',
                'rs.name as shop_name'
            )
            ->orderByDesc('pt.id')
            ->limit(20)
            ->get();

        $pendingCodRemittances = DeliveryJob::with(['deliveryAgent.user', 'repairRequest.requestedShop'])
            ->where('is_cod', true)
            ->whereNotNull('cod_collected_at')
            ->whereNull('cod_remitted_at')
            ->orderByDesc('cod_collected_at')
            ->get();

        return view('admin.financial-overview', [
            'entries'                 => $paginatedEntries,
            'totalCredits'            => $totalCredits,
            'totalDebits'             => $totalDebits,
            'netPlatformBalance'      => $netPlatformBalance,
            'totalCommissionRevenue'  => $totalCommissionRevenue,
            'totalDeliveryFees'       => $totalDeliveryFees,
            'totalCustomerInflow'     => $totalCustomerInflow,
            'totalVendorDisbursed'    => $totalVendorDisbursed,
            'totalVendorAllocated'    => $totalVendorAllocated,
            'totalRiderDisbursed'     => $totalRiderDisbursed,
            'pendingEscrowReserve'    => $pendingEscrowReserve,
            'pendingSettlementCount'  => $pendingSettlementCount,
            'totalRefunds'            => $totalRefunds,
            'fundDistribution'        => $fundDistribution,
            'shops'                   => $shops,
            'pendingRefundDisputes'   => $pendingRefundDisputes,
            'pendingCodRemittances'   => $pendingCodRemittances,
            'settledPayments'         => $settledPayments,
            'bestPerformingShops'     => $biMetrics['bestPerformingShops'],
            'platformIncomeTrend'     => $biMetrics['platformIncomeTrend'],
            'avgCommissionRatePct'    => $biMetrics['avgCommissionRatePct'],
            'selectedEntryType'       => $request->entry_type,
            'selectedDirection'       => $request->direction,
            'selectedShop'            => $request->shop_id,
            'searchTerm'              => $request->search,
            'ledgerFilterOptions'     => $ledgerFilterOptions,
            'activeLedgerFilters'     => $activeLedgerFilters,
        ]);
    }

    /* ------------------------------------------------------------------------
     * BLOCK 2: Manual Single Order Settlement Action
     * Merged from Original Meramot `AdminFinancePage::handleSettleSingle`
     * Uses Nawshad's `settleOrderWithCommission()` helper.
     * Route: POST /admin/financial-overview/settle
     * ------------------------------------------------------------------------ */
    public function settleManual(Request $request)
    {
        $validated = $request->validate([
            'shop_id' => 'required|exists:repair_shops,id',
            'gross_amount' => 'required|numeric|min:50',
            'payment_id' => 'nullable|integer',
            'note' => 'nullable|string|max:300',
        ]);

        $shop = RepairShop::with('vendorProfile')->findOrFail($validated['shop_id']);
        $vendorAmount = (float) $validated['gross_amount'];

        $customNote = !empty($validated['note'])
            ? '[Manual Settlement] ' . trim($validated['note'])
            : '[Manual Settlement] Admin manual order settlement';

        $result = self::settleOrderWithCommission(
            $vendorAmount,
            (int) $shop->id,
            $validated['payment_id'] ?? null,
            null,
            null,
            $customNote
        );

        return redirect()
            ->route('admin.financial-overview')
            ->with(
                'success',
                "Manual settlement posted for {$shop->name}: Customer Order ৳" . number_format($result['customer_inflow'], 2)
                . " | {$result['commission_rate_pct']}% Platform Fee ৳" . number_format($result['commission_amount'], 2)
                . " | 100% Vendor Earning ৳" . number_format($result['vendor_earning'], 2)
            );
    }

    /* ------------------------------------------------------------------------
     * BLOCK 3: Batch Escrow Payout Auto-Settlement Action
     * Merged from Original Meramot `AdminFinancePage::handleAutoSettle`
     * Disburses pending VENDOR_EARNING allocations into VENDOR_PAYOUT entries.
     * Route: POST /admin/financial-overview/auto-settle
     * ------------------------------------------------------------------------ */
    public function autoSettleBatch(Request $request)
    {
        $limit = max(1, min(50, (int) $request->input('limit', 20)));

        $candidateShopIds = FinancialLedger::query()
            ->whereNotNull('shop_id')
            ->whereIn('entry_type', ['VENDOR_EARNING', 'VENDOR_PAYOUT'])
            ->distinct()
            ->orderBy('shop_id', 'asc')
            ->pluck('shop_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $batchSummaries = !empty($candidateShopIds)
            ? VendorPayoutController::computeShopEscrowSummaryBatch($candidateShopIds)
            : [];

        $unsettledShops = collect($candidateShopIds)
            ->map(function (int $shopId) use ($batchSummaries) {
                return (object) [
                    'shop_id' => $shopId,
                    'unsettled_amount' => (float) ($batchSummaries[$shopId]['unsettled_balance'] ?? 0.0),
                ];
            })
            ->filter(fn ($row) => $row->unsettled_amount > 0.009)
            ->take($limit)
            ->values();

        $settledCount = 0;
        $totalDisbursed = 0.0;

        DB::transaction(function () use ($unsettledShops, &$settledCount, &$totalDisbursed) {
            foreach ($unsettledShops as $row) {
                $shopId = (int) $row->shop_id;
                $unsettledAmount = (float) $row->unsettled_amount;
                if ($unsettledAmount <= 0.009) {
                    continue;
                }

                $shop = RepairShop::find($shopId);
                $shopName = $shop?->name ?? "Shop #{$shopId}";

                $latestPaymentId = FinancialLedger::where('shop_id', $shopId)
                    ->where('entry_type', 'VENDOR_EARNING')
                    ->whereNotNull('payment_id')
                    ->latest('id')
                    ->value('payment_id');

                $matchingPendingPayout = VendorPayout::where('shop_id', $shopId)
                    ->where('status', 'PENDING')
                    ->whereBetween('amount', [$unsettledAmount - 0.02, $unsettledAmount + 0.02])
                    ->orderBy('id', 'asc')
                    ->first();

                if ($matchingPendingPayout) {
                    $matchingPendingPayout->update([
                        'amount' => $unsettledAmount,
                        'status' => 'PAID',
                        'paid_at' => now(),
                        'notes' => $matchingPendingPayout->notes ?: "Automated batch escrow settlement disbursed to {$shopName}",
                    ]);
                    $payout = $matchingPendingPayout;
                } else {
                    VendorPayout::where('shop_id', $shopId)
                        ->where('status', 'PENDING')
                        ->update([
                            'status' => 'CANCELLED',
                            'notes' => 'Superseded by full batch escrow settlement.',
                        ]);

                    $payout = VendorPayout::create([
                        'shop_id' => $shopId,
                        'amount' => $unsettledAmount,
                        'currency' => 'BDT',
                        'status' => 'PAID',
                        'reference_code' => 'PYT-AUTO-' . $shopId . '-' . strtoupper(Str::random(5)),
                        'notes' => "Automated batch escrow settlement disbursed to {$shopName}",
                        'paid_at' => now(),
                    ]);
                }

                self::logEntry(
                    'VENDOR_PAYOUT',
                    'DEBIT',
                    $unsettledAmount,
                    "Automated batch escrow settlement disbursed to {$shopName} (Ref {$payout->reference_code})",
                    [
                        'shop_id' => $shopId,
                        'payment_id' => $latestPaymentId,
                        'vendor_payout_id' => $payout->id,
                    ]
                );

                $settledCount++;
                $totalDisbursed += $unsettledAmount;
            }
        });

        if ($settledCount === 0) {
            return redirect()
                ->route('admin.financial-overview')
                ->with('success', 'Batch settlement check complete: All eligible vendor earning allocations have already been disbursed.');
        }

        return redirect()
            ->route('admin.financial-overview')
            ->with(
                'success',
                "Batch auto-settlement completed: Disbursed {$settledCount} vendor payout(s) totaling ৳" . number_format($totalDisbursed, 2) . "."
            );
    }

    /**
     * Bulk Delete or Undo Ledger Effects for selected audit/ledger entries.
     * Route: POST /admin/financial-overview/bulk-delete
     */
    public function bulkDelete(Request $request)
    {
        $validated = $request->validate([
            'entry_ids' => 'required|array|min:1',
            'entry_ids.*' => 'integer|exists:financial_ledgers,id',
            'delete_mode' => 'required|in:records_only,undo_effects',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['entry_ids'])));
        $mode = $validated['delete_mode'];

        // Strictly allow deletion ONLY for manual adjusted settlement audits
        $eligibleIds = FinancialLedger::whereIn('id', $ids)
            ->where(function ($q) {
                $q->where(function ($aq) {
                    $aq->where('entry_type', 'ADJUSTMENT')
                       ->whereRaw("LOWER(COALESCE(description, '')) NOT LIKE ?", ['%counter cash commission offset%']);
                })
                  ->orWhere('description', 'ILIKE', '%[Manual Settlement]%')
                  ->orWhere(function ($mq) {
                      $mq->whereNull('payment_id')
                         ->whereNull('invoice_id')
                         ->where('description', 'ILIKE', '%Customer settlement payment received for repair order%');
                  });
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($eligibleIds)) {
            return redirect()
                ->route('admin.financial-overview')
                ->with('warning', 'Only manual adjusted settlement audits can be deleted. Automated order, payout, and refund ledger entries remain immutable.');
        }

        $skippedCount = count($ids) - count($eligibleIds);
        $affectedCount = 0;
        DB::transaction(function () use ($eligibleIds, $mode, &$affectedCount) {
            if ($mode === 'undo_effects') {
                $affectedCount = DB::table('financial_ledgers')
                    ->whereIn('id', $eligibleIds)
                    ->delete();
            } else {
                $affectedCount = DB::table('financial_ledgers')
                    ->whereIn('id', $eligibleIds)
                    ->update(['hidden_at' => now()]);
            }

            if (class_exists(\App\Models\AuditLog::class)) {
                \App\Models\AuditLog::create([
                    'actor_id' => auth()->id(),
                    'action' => $mode === 'undo_effects' ? 'ledger_entries_undone' : 'ledger_records_hidden',
                    'target_resource' => 'financial_ledgers',
                    'payload_before' => ['entry_ids' => $eligibleIds],
                    'payload_after' => ['mode' => $mode, 'affected_count' => $affectedCount],
                    'ip_address' => request()->ip() ?? '127.0.0.1',
                ]);
            }
        });

        $msg = $mode === 'undo_effects'
            ? "Deleted {$affectedCount} manual audit record(s) and reversed their financial effects on totals and balances."
            : "Removed {$affectedCount} manual audit record(s) from the journal view while preserving ledger totals.";

        if ($skippedCount > 0) {
            $msg .= " ({$skippedCount} immutable system ledger entry/entries skipped.)";
        }

        return redirect()
            ->route('admin.financial-overview')
            ->with('success', $msg);
    }

    public static function isManualAdjustedAudit(FinancialLedger $entry): bool
    {
        if ($entry->entry_type === 'ADJUSTMENT') {
            return stripos((string) ($entry->description ?? ''), 'counter cash commission offset') === false;
        }

        $desc = (string) ($entry->description ?? '');
        if (stripos($desc, '[Manual Settlement]') !== false) {
            return true;
        }

        return is_null($entry->payment_id)
            && is_null($entry->invoice_id)
            && stripos($desc, 'Customer settlement payment received for repair order') !== false;
    }

    /**
     * Issue a Customer Refund (full or partial) against a settled PaymentTransaction
     * and record the DEBIT entry in FinancialLedger + refunds + dispute_cases.
     * Route: POST /admin/financial-overview/issue-refund
     */
    public function issueRefund(Request $request)
    {
        $validated = $request->validate([
            'payment_id' => 'required|integer|exists:payment_transactions,id',
            'refund_amount' => 'required|numeric|min:1',
            'reason' => 'required|string|max:300',
            'dispute_case_id' => 'nullable|integer',
        ]);

        $payment = PaymentTransaction::findOrFail($validated['payment_id']);
        $refundAmount = round((float) $validated['refund_amount'], 2);

        if ($payment->status === 'REFUNDED') {
            return redirect()->route('admin.financial-overview')
                ->with('warning', "Transaction {$payment->transaction_reference} has already been fully refunded.");
        }

        if ($payment->status !== 'PAID') {
            return back()->with('error', 'Only settled PAID transactions can be refunded.');
        }

        if ($refundAmount > (float) $payment->amount) {
            return redirect()->route('admin.financial-overview')
                ->withErrors(['refund_amount' => "Refund amount (৳{$refundAmount}) cannot exceed the paid amount (৳{$payment->amount})."]);
        }

        $shopId = $payment->invoice_id
            ? DB::table('invoices')->where('id', $payment->invoice_id)->value('shop_id')
            : FinancialLedger::where('payment_id', $payment->id)->whereNotNull('shop_id')->value('shop_id');
        $isFullRefund = $refundAmount >= round((float) $payment->amount - 0.01, 2);

        DB::transaction(function () use ($payment, $validated, $refundAmount, $shopId, $isFullRefund) {
            $disputeId = $validated['dispute_case_id'] ?? DB::table('dispute_cases')
                ->where('payment_id', $payment->id)
                ->whereIn('status', ['OPEN', 'INVESTIGATING', 'WAITING_EVIDENCE', 'WAITING_RESPONSE'])
                ->value('id');

            DB::table('refunds')->insert([
                'payment_id' => $payment->id,
                'dispute_case_id' => $disputeId ?: null,
                'approved_by_id' => auth()->id(),
                'amount' => $refundAmount,
                'reason' => trim($validated['reason']),
                'status' => 'PROCESSED',
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $payment->update([
                'status' => $isFullRefund ? 'REFUNDED' : 'PARTIALLY_REFUNDED',
            ]);

            if ($payment->invoice_id && $isFullRefund) {
                DB::table('invoices')->where('id', $payment->invoice_id)->update([
                    'status' => 'REFUNDED',
                    'updated_at' => now(),
                ]);
            }

            if ($disputeId) {
                DB::table('dispute_cases')->where('id', $disputeId)->update([
                    'status' => 'REFUNDED',
                    'resolution' => trim($validated['reason']),
                    'resolved_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($isFullRefund && $payment->repair_request_id) {
                $refundedOrder = \App\Models\RepairRequest::with('repairJob')->find($payment->repair_request_id);
                if ($refundedOrder) {
                    app(\App\Services\SparePartInventoryService::class)->restoreForOrder(
                        $refundedOrder,
                        \App\Models\SparePartStockMovement::TYPE_RETURN_RESTORE,
                        'Admin full refund',
                        auth()->id()
                    );
                }
            }

            $split = self::computeRefundSplit($payment, $refundAmount, $shopId ? (int) $shopId : null);

            DB::table('escrow_ledgers')->insert([
                'payment_id' => $payment->id,
                'repair_request_id' => $payment->repair_request_id,
                'customer_user_id' => $payment->user_id,
                'vendor_user_id' => $shopId ? RepairShop::with('vendorProfile')->find($shopId)?->vendorProfile?->user_id : null,
                'amount' => $refundAmount,
                'gross_amount' => $refundAmount,
                'platform_commission_amount' => $split['commission_reversal'],
                'vendor_net_amount' => $split['vendor_clawback'],
                'action' => 'REFUND',
                'note' => "Admin refund processed ({$payment->transaction_reference}): " . trim($validated['reason']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            self::logEntry(
                'REFUND',
                'DEBIT',
                $refundAmount,
                "Customer refund issued ({$payment->transaction_reference}) — " . trim($validated['reason']),
                [
                    'shop_id' => $shopId,
                    'payment_id' => $payment->id,
                    'invoice_id' => $payment->invoice_id,
                ]
            );

            if ($split['commission_reversal'] > 0.009) {
                self::logEntry(
                    'PLATFORM_COMMISSION',
                    'DEBIT',
                    $split['commission_reversal'],
                    "Platform commission reversal for refunded order ({$payment->transaction_reference})",
                    [
                        'shop_id' => $shopId,
                        'payment_id' => $payment->id,
                        'invoice_id' => $payment->invoice_id,
                    ]
                );
            }

            if (class_exists(\App\Models\AuditLog::class)) {
                \App\Models\AuditLog::create([
                    'actor_id' => auth()->id(),
                    'action' => 'admin_refund_issued',
                    'target_resource' => "payment_transactions:{$payment->id}",
                    'payload_before' => ['status' => 'PAID', 'amount' => $payment->amount],
                    'payload_after' => ['refund_amount' => $refundAmount, 'reason' => trim($validated['reason'])],
                    'ip_address' => request()->ip() ?? '127.0.0.1',
                ]);
            }
        });

        return redirect()
            ->route('admin.financial-overview')
            ->with('success', "Refund of ৳" . number_format($refundAmount, 2) . " issued for {$payment->transaction_reference} and logged to the Double-Entry Ledger.");
    }

    /**
     * Count how many workshops currently hold a positive unsettled escrow balance (batched).
     */
    public static function countUnsettledShops(): int
    {
        $candidateShopIds = FinancialLedger::query()
            ->whereNotNull('shop_id')
            ->where('entry_type', 'VENDOR_EARNING')
            ->distinct()
            ->pluck('shop_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($candidateShopIds)) {
            return 0;
        }

        $summaries = VendorPayoutController::computeShopEscrowSummaryBatch($candidateShopIds);

        return count(array_filter(
            $summaries,
            fn (array $s) => ((float) ($s['unsettled_balance'] ?? 0.0)) > 0.009
        ));
    }

    /**
     * Compute exact refund split between Vendor Earning clawback, Platform Fee reversal, and Delivery Logistics.
     */
    public static function computeRefundSplit(PaymentTransaction $payment, float $refundAmount, ?int $shopId = null): array
    {
        $ve = (float) FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'VENDOR_EARNING')
            ->sum('amount');
        $pc = (float) FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'PLATFORM_COMMISSION')
            ->where('direction', 'CREDIT')
            ->sum('amount');
        $df = (float) FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'DELIVERY_FEE')
            ->where('direction', 'CREDIT')
            ->sum('amount');

        if ($ve <= 0.009 && $pc <= 0.009) {
            return [
                'vendor_clawback' => 0.0,
                'commission_reversal' => 0.0,
                'delivery_reversal' => round($refundAmount, 2),
            ];
        }

        if ($ve > 0.009) {
            if ($refundAmount >= round((float) $payment->amount - 0.01, 2)) {
                $ratio = 1.0;
            } else {
                $orderPool = max(0.01, (float) $payment->amount > 0 ? (float) $payment->amount : round($ve + $pc + $df, 2));
                $ratio = min(1.0, $refundAmount / $orderPool);
            }
            $vendorClawback = round($ve * $ratio, 2);
            $commissionReversal = round($pc * $ratio, 2);
            $deliveryReversal = max(0.0, round($refundAmount - $vendorClawback - $commissionReversal, 2));

            return [
                'vendor_clawback' => $vendorClawback,
                'commission_reversal' => $commissionReversal,
                'delivery_reversal' => $deliveryReversal,
            ];
        }

        $resolvedShopId = $shopId ?: ($payment->invoice_id ? DB::table('invoices')->where('id', $payment->invoice_id)->value('shop_id') : null);
        $shop = $resolvedShopId ? RepairShop::with('vendorProfile')->find($resolvedShopId) : null;
        $rateDecimal = ServicePackageController::resolveCommissionRatePct($shop) / 100.0;

        $deliveryAmt = $payment->invoice_id ? (float) DB::table('invoices')->where('id', $payment->invoice_id)->value('delivery_amount') : 0.0;
        $deliveryReversal = min($refundAmount, max(0.0, $deliveryAmt));
        $orderShare = max(0.0, round($refundAmount - $deliveryReversal, 2));

        $vendorClawback = round($orderShare / (1.0 + $rateDecimal), 2);
        $commissionReversal = max(0.0, round($orderShare - $vendorClawback, 2));

        return [
            'vendor_clawback' => $vendorClawback,
            'commission_reversal' => $commissionReversal,
            'delivery_reversal' => $deliveryReversal,
        ];
    }

    /**
     * Aggregate vendor refund clawbacks & commission offsets across dynamic 5%–10% shop rates.
     */
    public static function computeRefundAccountingSummary(array $shopIds = []): array
    {
        $refundQuery = FinancialLedger::where('entry_type', 'REFUND');
        if (!empty($shopIds)) {
            $refundQuery->whereIn('shop_id', $shopIds);
        }
        $refundRows = $refundQuery->get(['shop_id', 'payment_id', 'amount']);

        if ($refundRows->isEmpty()) {
            return ['by_shop' => [], 'vendor_clawback' => 0.0, 'commission_offset' => 0.0];
        }

        $paymentIds = $refundRows->pluck('payment_id')->filter()->unique()->values()->all();
        $escrowRefundsByPayment = !empty($paymentIds)
            ? DB::table('escrow_ledgers')
                ->whereIn('payment_id', $paymentIds)
                ->where('action', 'REFUND')
                ->select(
                    'payment_id',
                    DB::raw('SUM(vendor_net_amount) as vendor_clawback'),
                    DB::raw('SUM(platform_commission_amount) as commission_offset')
                )
                ->groupBy('payment_id')
                ->get()
                ->keyBy('payment_id')
            : collect();

        $refundShopIds = $refundRows->pluck('shop_id')->filter()->unique()->values()->all();
        $shopRates = empty($refundShopIds)
            ? collect()
            : RepairShop::with('vendorProfile:id,commission_rate')
                ->whereIn('id', $refundShopIds)
                ->get(['id', 'vendor_profile_id'])
                ->mapWithKeys(fn ($s) => [(int) $s->id => ServicePackageController::resolveCommissionRatePct($s) / 100.0]);

        $byShop = [];
        $totalVendor = 0.0;
        $totalCommission = 0.0;

        foreach ($refundRows as $row) {
            $sId = (int) ($row->shop_id ?? 0);
            $pId = (int) ($row->payment_id ?? 0);
            $amt = (float) $row->amount;

            if ($pId > 0 && $escrowRefundsByPayment->has($pId)) {
                $eRow = $escrowRefundsByPayment->get($pId);
                $v = round((float) ($eRow->vendor_clawback ?? 0), 2);
                $c = round((float) ($eRow->commission_offset ?? 0), 2);
            } else {
                $r = (float) ($shopRates[$sId] ?? (VendorProfile::DEFAULT_COMMISSION_RATE / 100.0));
                $v = round($amt / (1.0 + $r), 2);
                $c = round($amt - $v, 2);
            }

            if ($sId > 0) {
                $byShop[$sId] = round(($byShop[$sId] ?? 0.0) + $v, 2);
            }
            $totalVendor = round($totalVendor + $v, 2);
            $totalCommission = round($totalCommission + $c, 2);
        }

        return [
            'by_shop' => $byShop,
            'vendor_clawback' => $totalVendor,
            'commission_offset' => $totalCommission,
        ];
    }

    public static function computeShopVendorClawbacks(array $shopIds = []): array
    {
        return self::computeRefundAccountingSummary($shopIds)['by_shop'];
    }

    public static function computeTotalVendorClawback(array $shopIds = []): float
    {
        return self::computeRefundAccountingSummary($shopIds)['vendor_clawback'];
    }

    /**
     * Allow Admin to adjust a workshop's platform commission fee strictly between 5% and 10%.
     * Route: POST /admin/shops/{shop}/commission-rate
     */
    public function updateShopCommissionRate(Request $request, RepairShop $shop)
    {
        $validated = $request->validate([
            'commission_rate' => 'required|numeric|min:' . VendorProfile::MIN_COMMISSION_RATE . '|max:' . VendorProfile::MAX_COMMISSION_RATE,
        ]);

        $newRate = round(
            min(VendorProfile::MAX_COMMISSION_RATE, max(VendorProfile::MIN_COMMISSION_RATE, (float) $validated['commission_rate'])),
            2
        );

        $shop->loadMissing('vendorProfile');
        $vp = $shop->vendorProfile;
        if (!$vp) {
            return redirect()->back()->with('warning', "Unable to update fee rate for {$shop->name}: missing linked vendor profile.");
        }

        $oldRate = $vp->effectiveCommissionRatePct();
        $vp->update(['commission_rate' => $newRate]);

        AuditLog::create([
            'actor_id' => auth()->id(),
            'action' => 'vendor_commission_rate_updated',
            'target_resource' => "vendor_profiles:{$vp->id}",
            'payload_before' => ['shop_id' => $shop->id, 'commission_rate' => $oldRate],
            'payload_after' => ['shop_id' => $shop->id, 'commission_rate' => $newRate],
            'ip_address' => $request->ip() ?? '127.0.0.1',
        ]);

        app(\App\Services\NotificationHubService::class)->notifyAdmins(
            sourceKey: 'ledger_changes',
            type: 'COMMISSION_UPDATED',
            title: "Commission Rate Updated: {$shop->name}",
            message: "Platform fee rate adjusted from {$oldRate}% to {$newRate}% for {$shop->name}.",
            actionUrl: '/admin/financial-overview'
        );

        return redirect()->back()->with(
            'success',
            "Updated platform fee rate for {$shop->name} to " . rtrim(rtrim(number_format($newRate, 2), '0'), '.') . "% (applied on workshop earnings, excluding pickup & delivery)."
        );
    }

    private static function hasLedgerColumnCached(string $table, string $column): bool
    {
        static $cache = [];
        if (app()->environment('testing')) {
            return Schema::hasColumn($table, $column);
        }
        $key = "{$table}.{$column}";
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $exists = (bool) \Illuminate\Support\Facades\Cache::remember(
            "meramot.schema.col.{$key}",
            3600,
            fn () => Schema::hasColumn($table, $column)
        );
        $cache[$key] = $exists;
        return $exists;
    }

    /**
     * Build ranked Best Performing Workshops & chronological Platform Income Rate Trend Analytics.
     */
    public static function buildShopPerformanceAndIncomeMetrics(): array
    {
        $shops = RepairShop::with('vendorProfile:id,verification_status,commission_rate')
            ->where('is_active', true)
            ->get(['id', 'vendor_profile_id', 'name', 'city', 'area', 'rating', 'review_count']);

        $ledgerByShop = FinancialLedger::whereNotNull('shop_id')
            ->whereIn('entry_type', ['VENDOR_EARNING', 'PLATFORM_COMMISSION', 'DELIVERY_FEE'])
            ->get(['shop_id', 'entry_type', 'direction', 'amount'])
            ->groupBy('shop_id');

        $shopClawbacks = self::computeShopVendorClawbacks();

        $completedJobsByShop = RepairJob::where('status', 'COMPLETED')
            ->select('shop_id', DB::raw('COUNT(*) as completed_count'))
            ->groupBy('shop_id')
            ->pluck('completed_count', 'shop_id');

        $bestPerformingShops = $shops->map(function (RepairShop $shop) use ($ledgerByShop, $shopClawbacks, $completedJobsByShop) {
            $entries = $ledgerByShop->get($shop->id, collect());
            $rawVendorEarning = (float) $entries->where('entry_type', 'VENDOR_EARNING')->sum('amount');
            $vendorClawback = (float) ($shopClawbacks[$shop->id] ?? 0.0);
            $netVendorEarning = max(0.0, round($rawVendorEarning - $vendorClawback, 2));

            $commCredit = (float) $entries->where('entry_type', 'PLATFORM_COMMISSION')->where('direction', 'CREDIT')->sum('amount');
            $commDebit = (float) $entries->where('entry_type', 'PLATFORM_COMMISSION')->where('direction', 'DEBIT')->sum('amount');
            $netCommission = max(0.0, round($commCredit - $commDebit, 2));

            $completedOrders = (int) ($completedJobsByShop[$shop->id] ?? 0);
            $rating = round((float) ($shop->rating ?? 0), 2);
            $reviewCount = (int) ($shop->review_count ?? 0);
            $ratePct = $shop->effectiveCommissionRatePct();

            // Dynamic tier guidance (5% reward for high volume/rating top performers, up to 10% standard/new tier)
            if ($completedOrders >= 5 && $rating >= 4.7) {
                $suggestedRate = 5.5;
                $tierBadge = 'Platinum Partner';
            } elseif ($completedOrders >= 3 && $rating >= 4.4) {
                $suggestedRate = 7.0;
                $tierBadge = 'Gold Performer';
            } elseif ($completedOrders >= 1 || $netVendorEarning > 0) {
                $suggestedRate = 8.5;
                $tierBadge = 'Verified Active';
            } else {
                $suggestedRate = 10.0;
                $tierBadge = 'Standard Onboarding';
            }

            $score = ($netVendorEarning / 500.0) + ($completedOrders * 6.0) + ($rating * 12.0) + ($reviewCount * 0.8);

            return [
                'shop_id' => (int) $shop->id,
                'name' => $shop->name,
                'city' => $shop->city,
                'area' => $shop->area,
                'is_verified' => (bool) ($shop->vendorProfile?->verification_status === 'approved' || $shop->is_verified),
                'rating' => $rating,
                'review_count' => $reviewCount,
                'completed_orders' => $completedOrders,
                'vendor_earning' => $netVendorEarning,
                'platform_commission' => $netCommission,
                'commission_rate_pct' => $ratePct,
                'suggested_rate_pct' => $suggestedRate,
                'tier_badge' => $tierBadge,
                'score' => round($score, 2),
            ];
        })
            ->sortByDesc('score')
            ->values()
            ->take(10);

        $avgCommissionRatePct = $shops->isNotEmpty()
            ? round((float) $shops->avg(fn (RepairShop $s) => $s->effectiveCommissionRatePct()), 2)
            : VendorProfile::DEFAULT_COMMISSION_RATE;

        // Build Platform Income Rate Trend across chronological periods
        $trendEntries = FinancialLedger::whereIn('entry_type', ['PLATFORM_COMMISSION', 'VENDOR_EARNING', 'DELIVERY_FEE'])
            ->get(['entry_type', 'direction', 'amount', 'effective_at', 'created_at']);

        $bdNow = Carbon::now(BdTime::tz());
        $datedEntries = $trendEntries->map(function ($entry) use ($bdNow) {
            $ts = $entry->effective_at ?: $entry->created_at;
            return [
                'date' => BdTime::parse($ts) ?? $bdNow->copy(),
                'entry_type' => $entry->entry_type,
                'direction' => strtoupper((string) $entry->direction),
                'amount' => (float) $entry->amount,
            ];
        });

        $minDate = $datedEntries->isNotEmpty() ? $datedEntries->min('date')->copy()->startOfDay() : $bdNow->copy()->subWeeks(7)->startOfWeek();
        $maxDate = $datedEntries->isNotEmpty() ? $datedEntries->max('date')->copy()->endOfDay() : $bdNow->copy()->endOfDay();
        if ($maxDate->lt($bdNow->copy()->startOfDay())) {
            $maxDate = $bdNow->copy()->endOfDay();
        }
        $spanDays = max(1, (int) $minDate->diffInDays($maxDate));
        $useWeekly = $spanDays > 21;

        $buckets = [];
        if ($useWeekly) {
            $bucketCount = min(10, max(6, (int) ceil($spanDays / 7)));
            $startWeek = $bdNow->copy()->startOfWeek()->subWeeks($bucketCount - 1);
            for ($i = 0; $i < $bucketCount; $i++) {
                $wStart = $startWeek->copy()->addWeeks($i);
                $wEnd = $wStart->copy()->endOfWeek();
                $key = $wStart->format('Y-m-d');
                $buckets[$key] = [
                    'key' => $key,
                    'label' => $wStart->format('d M'),
                    'start' => $wStart,
                    'end' => $wEnd,
                    'commission' => 0.0,
                    'delivery' => 0.0,
                    'vendor' => 0.0,
                ];
            }
        } else {
            $dayCount = min(8, max(5, $spanDays + 1));
            $startDay = $bdNow->copy()->startOfDay()->subDays($dayCount - 1);
            for ($i = 0; $i < $dayCount; $i++) {
                $dStart = $startDay->copy()->addDays($i);
                $dEnd = $dStart->copy()->endOfDay();
                $key = $dStart->format('Y-m-d');
                $buckets[$key] = [
                    'key' => $key,
                    'label' => $dStart->format('d M'),
                    'start' => $dStart,
                    'end' => $dEnd,
                    'commission' => 0.0,
                    'delivery' => 0.0,
                    'vendor' => 0.0,
                ];
            }
        }

        foreach ($datedEntries as $row) {
            foreach ($buckets as $k => $b) {
                if ($row['date']->betweenIncluded($b['start'], $b['end'])) {
                    if ($row['entry_type'] === 'PLATFORM_COMMISSION') {
                        $sign = $row['direction'] === 'DEBIT' ? -1.0 : 1.0;
                        $buckets[$k]['commission'] = round($buckets[$k]['commission'] + ($sign * $row['amount']), 2);
                    } elseif ($row['entry_type'] === 'DELIVERY_FEE' && $row['direction'] === 'CREDIT') {
                        $buckets[$k]['delivery'] = round($buckets[$k]['delivery'] + $row['amount'], 2);
                    } elseif ($row['entry_type'] === 'VENDOR_EARNING') {
                        $buckets[$k]['vendor'] = round($buckets[$k]['vendor'] + $row['amount'], 2);
                    }
                    break;
                }
            }
        }

        $series = array_values(array_map(function ($b) {
            $comm = max(0.0, round($b['commission'], 2));
            $deliv = max(0.0, round($b['delivery'], 2));
            $totalPlatform = round($comm + $deliv, 2);
            $effectiveFeeRate = $b['vendor'] > 0 ? round(($comm / $b['vendor']) * 100, 2) : 0.0;
            return [
                'label' => $b['label'],
                'commission' => $comm,
                'delivery' => $deliv,
                'platform_income' => $totalPlatform,
                'vendor_earning' => round($b['vendor'], 2),
                'effective_rate_pct' => $effectiveFeeRate,
            ];
        }, $buckets));

        $maxVal = max(100.0, ...array_map(fn ($p) => max($p['platform_income'], $p['commission'], 0.0), $series));
        $pointCount = max(1, count($series));
        $chartWidth = 640;
        $chartHeight = 190;
        $padX = 36;
        $padTop = 20;
        $padBottom = 26;
        $plotH = $chartHeight - $padTop - $padBottom;
        $plotW = $chartWidth - (2 * $padX);

        $svgPoints = [];
        $svgArea = [];
        foreach ($series as $idx => &$pt) {
            $x = $pointCount > 1
                ? round($padX + ($idx * ($plotW / ($pointCount - 1))), 1)
                : round($chartWidth / 2, 1);
            $yIncome = round($padTop + $plotH - (($pt['platform_income'] / $maxVal) * $plotH), 1);
            $yComm = round($padTop + $plotH - (($pt['commission'] / $maxVal) * $plotH), 1);
            $pt['x'] = $x;
            $pt['y_income'] = $yIncome;
            $pt['y_commission'] = $yComm;
            $svgPoints[] = "{$x},{$yIncome}";
            $svgArea[] = "{$x},{$yIncome}";
        }
        unset($pt);

        $polylinePoints = implode(' ', $svgPoints);
        $commPolylinePoints = implode(' ', array_map(fn ($p) => "{$p['x']},{$p['y_commission']}", $series));
        $firstX = $series[0]['x'] ?? $padX;
        $lastX = $series[count($series) - 1]['x'] ?? ($chartWidth - $padX);
        $baseY = $padTop + $plotH;
        $areaPoints = "{$firstX},{$baseY} " . implode(' ', $svgArea) . " {$lastX},{$baseY}";

        // Calculate Going Up vs Going Down rate comparing second half vs first half
        $mid = max(1, (int) floor(count($series) / 2));
        $firstHalf = array_slice($series, 0, $mid);
        $secondHalf = array_slice($series, $mid);
        $prevAvg = count($firstHalf) > 0 ? array_sum(array_column($firstHalf, 'platform_income')) / count($firstHalf) : 0.0;
        $recentAvg = count($secondHalf) > 0 ? array_sum(array_column($secondHalf, 'platform_income')) / count($secondHalf) : 0.0;

        $rateDeltaPct = $prevAvg > 0.01
            ? round((($recentAvg - $prevAvg) / $prevAvg) * 100, 1)
            : ($recentAvg > 0 ? 100.0 : 0.0);

        $direction = $rateDeltaPct > 1.0 ? 'UP' : ($rateDeltaPct < -1.0 ? 'DOWN' : 'STEADY');
        $trendLabel = $direction === 'UP'
            ? 'Going Up ▲'
            : ($direction === 'DOWN' ? 'Going Down ▼' : 'Steady ●');

        return [
            'bestPerformingShops' => $bestPerformingShops,
            'avgCommissionRatePct' => $avgCommissionRatePct,
            'platformIncomeTrend' => [
                'granularity' => $useWeekly ? 'Weekly' : 'Daily',
                'direction' => $direction,
                'trend_label' => $trendLabel,
                'rate_delta_pct' => $rateDeltaPct,
                'previous_period_avg' => round($prevAvg, 2),
                'recent_period_avg' => round($recentAvg, 2),
                'total_commission' => round(array_sum(array_column($series, 'commission')), 2),
                'total_delivery' => round(array_sum(array_column($series, 'delivery')), 2),
                'max_val' => $maxVal,
                'svg_width' => $chartWidth,
                'svg_height' => $chartHeight,
                'polyline_income' => $polylinePoints,
                'polyline_commission' => $commPolylinePoints,
                'area_income' => $areaPoints,
                'points' => $series,
            ],
        ];
    }

    /* ------------------------------------------------------------------------
     * BLOCK 4: Immutable Double-Entry Ledger Helper Methods
     * Original Author: Md. Nawshad Zaman Khan [23301622] (Commit 4742c9c)
     * ------------------------------------------------------------------------ */
    public static function logEntry(
        string $entryType,
        string $direction,
        float $amount,
        ?string $description = null,
        array $references = []
    ): FinancialLedger {
        return FinancialLedger::create([
            'entry_type'       => strtoupper($entryType),
            'direction'        => strtoupper($direction),
            'amount'           => round($amount, 2),
            'currency'         => 'BDT',
            'description'      => $description,
            'shop_id'          => $references['shop_id'] ?? null,
            'payment_id'       => $references['payment_id'] ?? null,
            'invoice_id'       => $references['invoice_id'] ?? null,
            'vendor_payout_id' => $references['vendor_payout_id'] ?? null,
            'effective_at'     => now(),
        ]);
    }

    /**
     * Confirm admin receipt of Cash-on-Delivery funds collected by a rider and
     * atomically settle vendor earning, platform commission, and delivery fee.
     * Route: POST /admin/financial-overview/remit-cod/{deliveryJob}
     */
    public function remitRiderCod(Request $request, DeliveryJob $deliveryJob)
    {
        if (auth()->user()?->role !== 'admin') {
            abort(403, 'Only administrators can confirm rider COD remittances.');
        }

        if (!$deliveryJob->is_cod) {
            return back()->with('warning', "Delivery Job #{$deliveryJob->id} is not a Cash on Delivery shipment.");
        }
        if (!$deliveryJob->cod_collected_at) {
            return back()->with('warning', "Delivery Job #{$deliveryJob->id} has not been collected by the rider yet.");
        }
        if ($deliveryJob->cod_remitted_at) {
            return back()->with('warning', "Cash on Delivery for Delivery Job #{$deliveryJob->id} was already remitted.");
        }

        $settledSummary = DB::transaction(function () use ($deliveryJob, $request) {
            $now = now();
            $deliveryJob->update(['cod_remitted_at' => $now]);

            $req = $deliveryJob->repairRequest()
                ->with(['requestedShop.vendorProfile', 'repairJob.shop.vendorProfile', 'bids.shop.vendorProfile', 'invoices', 'payments'])
                ->first();

            $payment = $req?->payments
                ?->filter(fn ($p) => strtoupper((string) $p->status) === 'PAID' && strtoupper((string) $p->payment_method) === 'CASH')
                ->sortByDesc('id')
                ->first()
                ?? $req?->payments
                    ?->filter(fn ($p) => strtoupper((string) $p->status) === 'PAID')
                    ->sortByDesc('id')
                    ->first();

            $invoice = $payment?->invoice_id
                ? $req?->invoices?->firstWhere('id', $payment->invoice_id)
                : $req?->invoices?->sortByDesc('id')->first();

            $shopId = $req?->repairJob?->shop_id
                ?? $req?->requested_shop_id
                ?? $req?->bids?->firstWhere('id', $req->selected_bid_id)?->shop_id
                ?? $invoice?->shop_id;

            $breakdown = $req ? \App\Services\OrderPricingEngine::forRepairRequest($req) : null;
            $vendorNet = round((float) ($invoice?->subtotal_amount ?? $breakdown['invoice_subtotal'] ?? $breakdown['items_subtotal'] ?? 0), 2);
            $commissionAmt = round((float) ($invoice?->commission_amount ?? $breakdown['escrow_fee'] ?? $breakdown['platform_fee'] ?? 0), 2);
            $deliveryAmt = round((float) ($invoice?->delivery_amount ?? $breakdown['delivery_fee'] ?? $breakdown['logistics_total'] ?? 0), 2);

            $voucherCodeUpper = strtoupper((string) ($req?->voucher_code ?? ''));
            $isFreeCourierVoucher = in_array($voucherCodeUpper, ['FREEDELIVERY', 'SHOPFREE', 'FREECOURIER'], true);
            if (!$isFreeCourierVoucher && $voucherCodeUpper !== '' && Schema::hasTable('vouchers')) {
                $vRow = $req?->voucher_id
                    ? \App\Models\Voucher::find($req->voucher_id)
                    : \App\Models\Voucher::where('code', $voucherCodeUpper)->first();
                $isFreeCourierVoucher = $vRow && $vRow->discount_type === \App\Models\Voucher::DISCOUNT_FREE_COURIER;
            }
            $deliveryDiscounted = $isFreeCourierVoucher
                ? min($deliveryAmt, (float) ($invoice?->discount_amount ?? $breakdown['discount_amount'] ?? 0))
                : 0.0;
            $netDeliveryFee = max(0.0, round($deliveryAmt - $deliveryDiscounted, 2));

            $shop = $shopId ? RepairShop::with('vendorProfile')->find($shopId) : null;
            $defaultRateDecimal = ServicePackageController::resolveCommissionRatePct($shop) / 100.0;
            $rateDecimal = ($vendorNet > 0.009 && $commissionAmt > 0.009)
                ? ($commissionAmt / $vendorNet)
                : $defaultRateDecimal;

            $alreadySettled = $payment
                ? FinancialLedger::where('payment_id', $payment->id)
                    ->whereIn('entry_type', ['PLATFORM_COMMISSION', 'VENDOR_EARNING'])
                    ->exists()
                : false;

            if ($shopId && $vendorNet > 0.009 && !$alreadySettled) {
                self::settleOrderWithCommission(
                    $vendorNet,
                    (int) $shopId,
                    $payment?->id,
                    $invoice?->id,
                    $rateDecimal,
                    "Rider COD remitted (Delivery Job #{$deliveryJob->id})"
                );
            }

            $hasDeliveryLedger = $payment
                ? FinancialLedger::where('payment_id', $payment->id)
                    ->where('entry_type', 'DELIVERY_FEE')
                    ->exists()
                : false;

            if ($netDeliveryFee > 0.009 && !$hasDeliveryLedger) {
                self::logEntry(
                    'DELIVERY_FEE',
                    'CREDIT',
                    $netDeliveryFee,
                    "Platform pickup & delivery logistics fee remitted from rider COD (Delivery Job #{$deliveryJob->id})",
                    [
                        'shop_id' => $shopId ? (int) $shopId : null,
                        'payment_id' => $payment?->id,
                        'invoice_id' => $invoice?->id,
                    ]
                );
            }

            AuditLog::create([
                'actor_id' => auth()->id(),
                'action' => 'rider_cod_remitted',
                'target_resource' => "delivery_jobs:{$deliveryJob->id}",
                'payload_before' => [
                    'cod_remitted_at' => null,
                    'cod_amount' => (float) $deliveryJob->cod_amount,
                ],
                'payload_after' => [
                    'cod_remitted_at' => $now->toIso8601String(),
                    'payment_id' => $payment?->id,
                    'invoice_id' => $invoice?->id,
                    'shop_id' => $shopId ? (int) $shopId : null,
                    'vendor_net' => $vendorNet,
                    'delivery_fee' => $netDeliveryFee,
                    'already_settled' => $alreadySettled,
                ],
                'ip_address' => $request->ip() ?? '127.0.0.1',
            ]);

            return [
                'vendor_net' => $vendorNet,
                'delivery_fee' => $netDeliveryFee,
            ];
        });

        return redirect()
            ->back()
            ->with(
                'success',
                "COD remittance confirmed for Delivery Job #{$deliveryJob->id} (৳"
                . number_format((float) $deliveryJob->cod_amount, 2)
                . ") and settled to the Double-Entry Ledger (Vendor ৳"
                . number_format((float) $settledSummary['vendor_net'], 2)
                . ", Logistics ৳"
                . number_format((float) $settledSummary['delivery_fee'], 2)
                . ').'
            );
    }

    /**
     * Record owed platform commission for Counter Cash orders (IN_SHOP / STORE_PICKUP + CASH)
     * where the vendor already collected the customer's cash directly.
     *
     * Does NOT credit fake CUSTOMER_PAYMENT into Meramot Treasury and does NOT credit
     * withdrawable VENDOR_EARNING — instead offsets the owed commission from vendor payouts.
     */
    public static function settleCounterCashCommission(
        float $vendorNet,
        int $shopId,
        int $paymentId,
        int $invoiceId,
        float $commissionRateDecimal,
        string $referenceNote = ''
    ): void {
        if (FinancialLedger::where('payment_id', $paymentId)->where('entry_type', 'PLATFORM_COMMISSION')->exists()) {
            return;
        }

        $normalized = $commissionRateDecimal > 1.0 ? ($commissionRateDecimal / 100.0) : $commissionRateDecimal;
        $rateDecimal = min(
            VendorProfile::MAX_COMMISSION_RATE / 100.0,
            max(VendorProfile::MIN_COMMISSION_RATE / 100.0, $normalized)
        );

        $vendorAmount = round(max(0.0, $vendorNet), 2);
        $commission = round($vendorAmount * $rateDecimal, 2);
        if ($commission <= 0.009) {
            return;
        }

        $ratePct = round($rateDecimal * 100, 2);
        $rateLabel = rtrim(rtrim(number_format($ratePct, 2), '0'), '.');
        $noteSuffix = trim($referenceNote) !== '' ? ' — Note: ' . trim($referenceNote) : '';
        $wasAlreadySuppressed = \App\Services\NotificationHubService::$suppressAutoLedgerHook;

        \App\Services\NotificationHubService::withoutAutoLedgerNotifications(function () use (
            $commission, $vendorAmount, $rateLabel, $shopId, $paymentId, $invoiceId, $noteSuffix
        ) {
            self::logEntry(
                'PLATFORM_COMMISSION',
                'CREDIT',
                $commission,
                "Counter cash commission owed by vendor ({$rateLabel}% on ৳{$vendorAmount}; Shop #{$shopId}){$noteSuffix}",
                [
                    'shop_id' => $shopId,
                    'payment_id' => $paymentId,
                    'invoice_id' => $invoiceId,
                ]
            );

            self::logEntry(
                'ADJUSTMENT',
                'DEBIT',
                $commission,
                "Counter cash commission offset against vendor payout ({$rateLabel}% on ৳{$vendorAmount}; Shop #{$shopId}){$noteSuffix}",
                [
                    'shop_id' => $shopId,
                    'payment_id' => $paymentId,
                    'invoice_id' => $invoiceId,
                ]
            );
        });

        if (!$wasAlreadySuppressed && (!app()->runningInConsole() || app()->runningUnitTests())) {
            app(\App\Services\NotificationHubService::class)->notifyAdmins(
                sourceKey: 'ledger_changes',
                type: 'LEDGER_SETTLEMENT',
                title: "Counter Cash Commission Logged (Shop #{$shopId})",
                message: "Counter cash commission owed by vendor: ৳" . number_format($commission, 2) . " ({$rateLabel}% of ৳" . number_format($vendorAmount, 2) . ").",
                actionUrl: '/admin/financial-overview'
            );
        }
    }

    /**
     * Helper to process a completed order settlement under the exclusive platform-fee policy:
     *   - 100% of listed/quoted service or spare-part price ($vendorSubtotal) goes to Vendor Earning.
     *   - Shop's dynamic platform fee (5%–10%, excl. pickup & delivery) is added on top for Platform Commission.
     * 1. Customer Payment (CREDIT vendorSubtotal + commissionAmount, excl. delivery)
     * 2. Platform Commission (CREDIT 5%–10% commission)
     * 3. Vendor Earning (DEBIT 100% vendorSubtotal allocated to vendor escrow)
     */
    public static function settleOrderWithCommission(
        float $vendorSubtotal,
        int $shopId,
        ?int $paymentId = null,
        ?int $invoiceId = null,
        ?float $commissionRate = null,
        ?string $customNote = null
    ): array {
        if ($commissionRate === null) {
            $shop = RepairShop::with('vendorProfile')->find($shopId);
            $rateDecimal = ServicePackageController::resolveCommissionRatePct($shop) / 100.0;
        } else {
            $normalized = $commissionRate > 1.0 ? ($commissionRate / 100.0) : $commissionRate;
            $rateDecimal = min(
                VendorProfile::MAX_COMMISSION_RATE / 100.0,
                max(VendorProfile::MIN_COMMISSION_RATE / 100.0, $normalized)
            );
        }

        $vendorEarning = round($vendorSubtotal, 2);
        $commissionAmount = round($vendorEarning * $rateDecimal, 2);
        $customerSettlement = round($vendorEarning + $commissionAmount, 2);
        $ratePct = round($rateDecimal * 100, 2);
        $rateLabel = rtrim(rtrim(number_format($ratePct, 2), '0'), '.');
        $noteSuffix = $customNote ? " — Note: {$customNote}" : '';

        $wasAlreadySuppressed = \App\Services\NotificationHubService::$suppressAutoLedgerHook;

        // Suppress individual row hooks when settling a single multi-entry order bundle
        $entries = \App\Services\NotificationHubService::withoutAutoLedgerNotifications(function () use (
            $customerSettlement, $vendorEarning, $commissionAmount, $rateLabel, $shopId, $paymentId, $invoiceId, $noteSuffix
        ) {
            // 1. Credit customer settlement payment into platform account (vendor earning + platform fee, excl. delivery)
            $paymentEntry = self::logEntry(
                'CUSTOMER_PAYMENT',
                'CREDIT',
                $customerSettlement,
                "Customer settlement payment received (Vendor ৳{$vendorEarning} + {$rateLabel}% Fee ৳{$commissionAmount}; Shop #{$shopId}){$noteSuffix}",
                ['shop_id' => $shopId, 'payment_id' => $paymentId, 'invoice_id' => $invoiceId]
            );

            // 2. Credit dynamic 5%–10% platform commission
            $commissionEntry = self::logEntry(
                'PLATFORM_COMMISSION',
                'CREDIT',
                $commissionAmount,
                "{$rateLabel}% platform fee on vendor earning ৳{$vendorEarning} (excl. pickup & delivery){$noteSuffix}",
                ['shop_id' => $shopId, 'payment_id' => $paymentId, 'invoice_id' => $invoiceId]
            );

            // 3. Allocate 100% of vendor listed price to vendor escrow liability
            $vendorEntry = self::logEntry(
                'VENDOR_EARNING',
                'DEBIT',
                $vendorEarning,
                "100% vendor earning allocated to workshop escrow (৳{$vendorEarning}){$noteSuffix}",
                ['shop_id' => $shopId, 'payment_id' => $paymentId, 'invoice_id' => $invoiceId]
            );

            return [$paymentEntry, $commissionEntry, $vendorEntry];
        });

        [$paymentEntry, $commissionEntry, $vendorEntry] = $entries;

        if (!$wasAlreadySuppressed && (!app()->runningInConsole() || app()->runningUnitTests())) {
            app(\App\Services\NotificationHubService::class)->notifyAdmins(
                sourceKey: 'ledger_changes',
                type: 'LEDGER_SETTLEMENT',
                title: "Order Settlement Recorded (Shop #{$shopId})",
                message: "Customer payment ৳" . number_format($customerSettlement, 2) . " settled ({$rateLabel}% fee ৳" . number_format($commissionAmount, 2) . ").",
                actionUrl: '/admin/financial-overview'
            );
        }

        return [
            'payment_entry'       => $paymentEntry,
            'commission_entry'    => $commissionEntry,
            'vendor_entry'        => $vendorEntry,
            'commission_amount'   => $commissionAmount,
            'vendor_earning'      => $vendorEarning,
            'customer_inflow'     => $customerSettlement,
            'commission_rate_pct' => $ratePct,
        ];
    }
}
