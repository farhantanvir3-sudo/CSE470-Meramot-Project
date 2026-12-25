<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DeliveryJob;
use App\Models\RiderEarnings;
use App\Models\VendorPayout;
use App\Services\MultiChannelNotificationService;
use App\Support\BdTime;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * FEATURE R3: Delivery Agent Earnings Ledger & Payout Tracker
 * ============================================================================
 * Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
 * Sprint: Sprint 3
 * Architectural Layer: Controller (RiderLedgerController)
 * Models Touched: RiderEarnings, VendorPayout, DeliveryAgent, AuditLog
 * View Rendered: frontend/views/delivery/earnings.blade.php
 * ============================================================================
 */
class RiderLedgerController extends Controller
{
    public const MIN_PAYOUT_THRESHOLD = 500.00;

    /**
     * Display rider earnings overview, trip ledger, and payout withdrawal history.
     * Route: GET /delivery/earnings
     */
    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Please sign in again.'], 401)
                : redirect('/delivery/login')->with('warning', 'Please sign in again.');
        }

        if ($user->role === 'admin') {
            $agent = null;
        } else {
            $agent = app(DeliveryPortalController::class)->resolveAuthenticatedAgent($request);
            if (!$agent) {
                return $request->expectsJson()
                    ? response()->json(['message' => 'Approved active courier credentials are required.'], 403)
                    : redirect('/delivery/login')->with('warning', 'Please sign in again.');
            }
        }

        $totalEarned = 0.0;
        $unsettledBalance = 0.0;
        $pendingWithdrawal = 0.0;
        $settledBalance = 0.0;
        $totalCompletedTrips = 0;

        if ($agent) {
            $aggRows = RiderEarnings::where('delivery_agent_id', $agent->id)
                ->selectRaw("LOWER(COALESCE(payout_status, 'unpaid')) as ps, COUNT(*) as cnt, COALESCE(SUM(total_earned), 0) as sum_amt")
                ->groupByRaw("LOWER(COALESCE(payout_status, 'unpaid'))")
                ->get();

            foreach ($aggRows as $row) {
                $amt = (float) $row->sum_amt;
                $cnt = (int) $row->cnt;
                $totalEarned += $amt;
                $totalCompletedTrips += $cnt;
                match ((string) $row->ps) {
                    'unpaid' => $unsettledBalance += $amt,
                    'requested' => $pendingWithdrawal += $amt,
                    'settled' => $settledBalance += $amt,
                    default => null,
                };
            }
        }

        $totalEarned = round($totalEarned, 2);
        $unsettledBalance = round($unsettledBalance, 2);
        $pendingWithdrawal = round($pendingWithdrawal, 2);
        $settledBalance = round($settledBalance, 2);
        $minThreshold = self::MIN_PAYOUT_THRESHOLD;
        $canWithdraw = (bool) ($agent && $unsettledBalance >= $minThreshold);

        $earnings = $agent
            ? RiderEarnings::with(['deliveryJob.repairRequest'])
                ->leftJoin('delivery_jobs', 'delivery_jobs.id', '=', 'rider_earnings.delivery_job_id')
                ->where('rider_earnings.delivery_agent_id', $agent->id)
                ->select('rider_earnings.*')
                ->orderByRaw('COALESCE(delivery_jobs.delivered_at, rider_earnings.created_at) DESC')
                ->orderByDesc('rider_earnings.id')
                ->paginate(12)
                ->withQueryString()
            : new LengthAwarePaginator([], 0, 12);

        $payoutHistory = $agent
            ? VendorPayout::where('delivery_agent_id', $agent->id)->orderByDesc('id')->get()
            : collect();

        $pendingCodJobs = $agent
            ? DeliveryJob::with('repairRequest.requestedShop')
                ->where('delivery_agent_id', $agent->id)
                ->where('is_cod', true)
                ->whereNotNull('cod_collected_at')
                ->whereNull('cod_remitted_at')
                ->orderByDesc('cod_collected_at')
                ->get()
            : collect();
        $codCashHeldTotal = round((float) $pendingCodJobs->sum('cod_amount'), 2);

        return view('delivery.earnings', compact(
            'agent',
            'earnings',
            'totalEarned',
            'unsettledBalance',
            'pendingWithdrawal',
            'settledBalance',
            'totalCompletedTrips',
            'canWithdraw',
            'payoutHistory',
            'pendingCodJobs',
            'codCashHeldTotal',
            'minThreshold'
        ));
    }

    /**
     * Save preferred mobile wallet / bank payout account for the delivery agent.
     * Route: POST /delivery/payout/settings
     */
    public function savePayoutSettings(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Please sign in again.'], 401)
                : redirect('/delivery/login')->with('warning', 'Please sign in again.');
        }

        $agent = app(DeliveryPortalController::class)->resolveAuthenticatedAgent($request);
        if (!$agent) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Approved active courier credentials are required.'], 403)
                : redirect('/delivery/login')->with('warning', 'Please sign in again.');
        }

        $validated = $request->validate([
            'payout_method' => 'required|string|in:BKASH,NAGAD,ROCKET,BANK',
            'payout_account_number' => 'required|string|min:6|max:60',
        ]);

        $agent->update([
            'payout_method' => strtoupper($validated['payout_method']),
            'payout_account_number' => trim($validated['payout_account_number']),
        ]);

        return redirect()
            ->route('delivery.earnings')
            ->with('success', 'Courier payout destination saved (' . strtoupper($validated['payout_method']) . ' • ' . $agent->payout_account_number . ').');
    }

    /**
     * Request instant payout withdrawal for rider (requires >= 500 BDT unsettled balance).
     * Preserves delivery_agents.total_earnings == SUM(rider_earnings.total_earned) invariant.
     * Route: POST /delivery/payout/request
     */
    public function requestPayout(Request $request, MultiChannelNotificationService $notifier)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Please sign in again.'], 401)
                : redirect('/delivery/login')->with('warning', 'Please sign in again.');
        }

        if ($user->role === 'admin') {
            return redirect('/delivery/earnings')->with('warning', 'Only active delivery partners with a courier wallet can submit withdrawal requests.');
        }

        $agent = app(DeliveryPortalController::class)->resolveAuthenticatedAgent($request);
        if (!$agent) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Approved active courier credentials are required.'], 403);
            }
            return redirect('/delivery/login')->with('warning', 'Please sign in again.');
        }

        $validated = $request->validate([
            'payout_method' => 'nullable|string|in:BKASH,NAGAD,ROCKET,BANK',
            'payout_account_number' => 'nullable|string|min:6|max:60',
        ]);

        $payoutMethod = strtoupper((string) ($validated['payout_method'] ?? $agent->payout_method ?? 'BKASH'));
        $payoutAccount = trim((string) ($validated['payout_account_number'] ?? $agent->payout_account_number ?? $user->phone ?? ''));

        if ($payoutAccount === '') {
            return redirect('/delivery/earnings')->withErrors([
                'payout_account_number' => 'Please enter your bKash, Nagad, or bank account number before requesting a payout.',
            ]);
        }

        $unsettledAmount = round((float) RiderEarnings::where('delivery_agent_id', $agent->id)
            ->where('payout_status', 'unpaid')
            ->sum('total_earned'), 2);

        if ($unsettledAmount < self::MIN_PAYOUT_THRESHOLD) {
            return redirect('/delivery/earnings')->with(
                'warning',
                'Minimum withdrawal amount is BDT ' . number_format(self::MIN_PAYOUT_THRESHOLD, 2)
                . '. Your current unsettled wallet balance is BDT ' . number_format($unsettledAmount, 2) . '.'
            );
        }

        $payout = DB::transaction(function () use ($agent, $user, $payoutMethod, $payoutAccount, $unsettledAmount) {
            $lockedRows = RiderEarnings::where('delivery_agent_id', $agent->id)
                ->where('payout_status', 'unpaid')
                ->lockForUpdate()
                ->get();

            $lockedSum = round((float) $lockedRows->sum('total_earned'), 2);
            if ($lockedSum < self::MIN_PAYOUT_THRESHOLD) {
                return null;
            }

            $agent->update([
                'payout_method' => $payoutMethod,
                'payout_account_number' => $payoutAccount,
            ]);

            $refCode = 'RDR-PYT-' . $agent->id . '-' . strtoupper(Str::random(5));

            $payout = VendorPayout::create([
                'shop_id' => null,
                'delivery_agent_id' => $agent->id,
                'amount' => $lockedSum,
                'gross_reference_amount' => $lockedSum,
                'commission_deducted' => 0.00,
                'currency' => 'BDT',
                'payout_method' => $payoutMethod,
                'payout_account' => $payoutAccount,
                'status' => 'PENDING',
                'reference_code' => $refCode,
                'notes' => "Courier payout request ({$lockedRows->count()} completed trips) via {$payoutMethod} ({$payoutAccount})",
            ]);

            RiderEarnings::whereIn('id', $lockedRows->pluck('id')->all())->update([
                'payout_status' => 'requested',
                'payout_reference' => $refCode,
            ]);

            AuditLog::create([
                'actor_id' => $user->id,
                'action' => 'rider_payout_requested',
                'target_resource' => "vendor_payouts:{$payout->id}",
                'payload_before' => ['unsettled_balance' => $lockedSum],
                'payload_after' => [
                    'reference_code' => $refCode,
                    'amount' => $lockedSum,
                    'method' => $payoutMethod,
                    'account' => $payoutAccount,
                ],
                'ip_address' => request()->ip() ?? '127.0.0.1',
            ]);

            return $payout;
        });

        if (!$payout) {
            return redirect('/delivery/earnings')->with('warning', 'No eligible unsettled balance available for withdrawal.');
        }

        try {
            $notifier->notifyUser(
                user: $user,
                eventType: 'RIDER_PAYOUT_REQUESTED',
                title: "Courier Payout Requested ({$payout->reference_code})",
                message: "Your withdrawal request of BDT " . number_format((float) $payout->amount, 2) . " to {$payoutMethod} ({$payoutAccount}) has been queued for Admin disbursement.",
                actionUrl: '/delivery/earnings',
                severity: 'info',
                sendEmail: true,
                sendSms: false
            );
        } catch (\Throwable $e) {
            // Non-blocking notification
        }

        return redirect('/delivery/earnings')->with(
            'success',
            "Withdrawal request {$payout->reference_code} for BDT " . number_format((float) $payout->amount, 2) . " submitted to Meramot Treasury ({$payoutMethod} • {$payoutAccount})."
        );
    }
}
