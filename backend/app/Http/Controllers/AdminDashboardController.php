<?php

namespace App\Http\Controllers;

use App\Models\DeliveryAgent;
use App\Models\FinancialLedger;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Meramot Unified Admin Console Hub Controller
 * ============================================================================
 * Author: Farhan Tanvir [Student ID: 22299179] (Team Lead)
 * Connects all Sprint 1 Governance & Operations Desks:
 *   - Feature R11: Vendor Onboarding & Business Profile Verification (Farhan)
 *   - Feature R1:  Delivery Agent Onboarding & Verification (Md. Nafiul Islam)
 *   - Feature R16: Platform Financial Double-Entry Ledger (Md. Nawshad Zaman Khan)
 *   - Feature R6/R7: Nationwide Shop Directory & Live Repair Requests (Shanid)
 * ============================================================================
 */
class AdminDashboardController extends Controller
{
    public function index()
    {
        $computeKpisAndBi = function (): array {
            $ledgerAgg = FinancialLedger::whereIn('entry_type', ['PLATFORM_COMMISSION', 'CUSTOMER_PAYMENT'])
                ->select('entry_type', 'direction', DB::raw('COALESCE(SUM(amount), 0) as total_amount'))
                ->groupBy('entry_type', 'direction')
                ->get();

            $commissionNonDebit = 0.0;
            $commissionDebit = 0.0;
            $platformVolume = 0.0;

            foreach ($ledgerAgg as $row) {
                $amt = (float) $row->total_amount;
                if ($row->entry_type === 'PLATFORM_COMMISSION') {
                    if (strtoupper((string) $row->direction) === 'DEBIT') {
                        $commissionDebit += $amt;
                    } else {
                        $commissionNonDebit += $amt;
                    }
                } elseif ($row->entry_type === 'CUSTOMER_PAYMENT') {
                    $platformVolume += $amt;
                }
            }

            $netCommission = $commissionNonDebit - $commissionDebit;

            $vpStats = VendorProfile::selectRaw("
                COALESCE(SUM(CASE WHEN is_branched = TRUE THEN 1 ELSE 0 END), 0) as branched_brands,
                COALESCE(SUM(CASE WHEN verification_status IN ('pending', 'under_review') THEN 1 ELSE 0 END), 0) as pending_vendors
            ")->first();

            $riderStats = DeliveryAgent::selectRaw("
                COALESCE(SUM(CASE WHEN registration_status = 'PENDING' THEN 1 ELSE 0 END), 0) as pending_riders,
                COALESCE(SUM(CASE WHEN registration_status = 'APPROVED' THEN 1 ELSE 0 END), 0) as approved_riders
            ")->first();

            $kpis = [
                'total_users' => User::count(),
                'public_shops' => RepairShop::where('is_active', true)->where('is_public', true)->count(),
                'branched_brands' => (int) ($vpStats->branched_brands ?? 0),
                'pending_vendors' => (int) ($vpStats->pending_vendors ?? 0),
                'pending_riders' => (int) ($riderStats->pending_riders ?? 0),
                'approved_riders' => (int) ($riderStats->approved_riders ?? 0),
                'pending_warranty_claims' => self::hasTableCached('warranty_claims')
                    ? \App\Models\WarrantyClaim::where('status', \App\Models\WarrantyClaim::STATUS_PENDING)->count()
                    : 0,
                'pending_sms_subscriptions' => self::hasTableCached('vendor_subscription_requests')
                    ? \App\Models\VendorSubscriptionRequest::where('status', \App\Models\VendorSubscriptionRequest::STATUS_PENDING)->count()
                    : 0,
                'open_requests' => RepairRequest::whereIn('status', ['PENDING', 'BIDDING', 'ASSIGNED', 'WAITING_APPROVAL', 'REPAIRING'])->count(),
                'platform_volume' => $platformVolume,
                'platform_commission' => max(0.0, round($netCommission, 2)),
                'unsettled_tx_count' => AdminLedgerController::countUnsettledShops() + PaymentTransaction::where('status', 'PENDING')->count(),
            ];

            $biMetrics = AdminLedgerController::buildShopPerformanceAndIncomeMetrics();

            return compact('kpis', 'biMetrics');
        };

        $cachedSummary = app()->environment('testing')
            ? $computeKpisAndBi()
            : Cache::remember('meramot.admin.dashboard_kpis.v1', 30, $computeKpisAndBi);

        $kpis = $cachedSummary['kpis'];
        $biMetrics = $cachedSummary['biMetrics'];

        $recentPendingVendors = VendorProfile::with(['user', 'shops'])
            ->whereIn('verification_status', ['pending', 'under_review'])
            ->latest()
            ->take(4)
            ->get();

        $recentPendingRiders = DeliveryAgent::with('user')
            ->where('registration_status', 'PENDING')
            ->latest()
            ->take(4)
            ->get();

        $recentRequests = RepairRequest::with(['customer', 'requestedShop'])
            ->latest()
            ->take(5)
            ->get();

        $bestPerformingShops = $biMetrics['bestPerformingShops'];
        $platformIncomeTrend = $biMetrics['platformIncomeTrend'];
        $avgCommissionRatePct = $biMetrics['avgCommissionRatePct'];
        $featuredVoucherStackHealth = app(\App\Services\VoucherService::class)->getAdminFeaturedStackHealth();

        return view('admin.dashboard', compact(
            'kpis',
            'recentPendingVendors',
            'recentPendingRiders',
            'recentRequests',
            'bestPerformingShops',
            'platformIncomeTrend',
            'avgCommissionRatePct',
            'featuredVoucherStackHealth'
        ));
    }

    private static function hasTableCached(string $table): bool
    {
        static $cache = [];
        if (app()->environment('testing')) {
            return Schema::hasTable($table);
        }
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }
        $exists = (bool) \Illuminate\Support\Facades\Cache::remember(
            "meramot.schema.table.{$table}",
            3600,
            fn () => Schema::hasTable($table)
        );
        $cache[$table] = $exists;
        return $exists;
    }
}
