<?php

namespace App\Http\Controllers;

use App\Models\DeliveryJob;
use App\Services\SandboxDemoService;
use App\Support\BdTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controls the toggleable Sandbox Sprint Demo Mode and its session-scoped
 * live OTP Inspector HUD / Inbox.
 */
class SandboxDemoController extends Controller
{
    /**
     * Toggle Sandbox Sprint Demo Mode on or off alongside Dev Mode.
     * Route: POST /dev/sandbox-demo/toggle
     */
    public function toggle(Request $request)
    {
        if (!SandboxDemoService::canUseDemoMode()) {
            abort(403, 'Sandbox demo mode is disabled in this environment.');
        }

        $next = $request->has('enabled')
            ? $request->boolean('enabled')
            : !SandboxDemoService::isEnabled();

        if ($next && !SandboxDemoService::isAuthorized($request)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'enabled' => false,
                    'message' => 'Unauthorized to enable Dev or Sandbox Sprint Demo Mode.',
                ], 403);
            }
            abort(403, 'Unauthorized to enable Dev or Sandbox Sprint Demo Mode.');
        }

        SandboxDemoService::setEnabled($request, $next, true);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'enabled' => SandboxDemoService::isEnabled(),
                'dev_mode' => (bool) $request->session()->get('dev_mode', false),
                'otps' => SandboxDemoService::getOtps(),
            ]);
        }

        return back()->with(
            'success',
            $next
                ? 'Sandbox Sprint Demo Mode enabled — all OTPs are now visible in the Sandbox OTP HUD.'
                : 'Sandbox Sprint Demo Mode turned off and session OTPs cleared.'
        );
    }

    /**
     * Return active session OTPs plus relevant delivery handover OTPs when enabled.
     * Route: GET /dev/sandbox-demo/otps
     */
    public function otps(Request $request): JsonResponse
    {
        if (!SandboxDemoService::isAuthorized($request) || !SandboxDemoService::isEnabled()) {
            return response()->json([
                'ok' => false,
                'enabled' => false,
                'message' => 'Sandbox Sprint Demo Mode is currently off or unauthorized.',
            ], 403);
        }

        $otps = SandboxDemoService::getOtps();

        // Surface active delivery job pickup/dropoff handover OTPs for the signed-in role
        $user = $request->user();
        if ($user) {
            $jobsQuery = DeliveryJob::with('repairRequest')
                ->whereNotIn('status', ['DELIVERED', 'COMPLETED', 'CANCELLED'])
                ->latest('updated_at');

            if (in_array($user->role, ['delivery_agent', 'delivery'], true)) {
                $agentId = $user->deliveryAgent?->id;
                if ($agentId) {
                    $jobsQuery->where('delivery_agent_id', $agentId);
                } else {
                    $jobsQuery->whereRaw('1 = 0');
                }
            } elseif ($user->role === 'customer') {
                $jobsQuery->whereHas('repairRequest', fn ($q) => $q->where('customer_id', $user->id));
            } elseif ($user->role === 'vendor') {
                $vpId = $user->vendorProfile?->id;
                if ($vpId) {
                    $jobsQuery->whereHas('repairRequest.requestedShop', fn ($q) => $q->where('vendor_profile_id', $vpId));
                } else {
                    $jobsQuery->whereRaw('1 = 0');
                }
            }

            foreach ($jobsQuery->take(3)->get() as $job) {
                if (!empty($job->pickup_otp)) {
                    $otps[] = [
                        'id' => 'handover_p_' . $job->id,
                        'channel' => 'HANDOVER',
                        'type' => "Pickup Handover OTP (Job #{$job->id})",
                        'recipient' => 'Order #' . ($job->repair_request_id ?? $job->id),
                        'code' => (string) $job->pickup_otp,
                        'message' => 'Active pickup verification code (' . $job->status . ')',
                        'created_at' => BdTime::format($job->updated_at, 'H:i:s', 'Active'),
                    ];
                }
                if (!empty($job->dropoff_otp)) {
                    $otps[] = [
                        'id' => 'handover_d_' . $job->id,
                        'channel' => 'HANDOVER',
                        'type' => "Dropoff Handover OTP (Job #{$job->id})",
                        'recipient' => 'Order #' . ($job->repair_request_id ?? $job->id),
                        'code' => (string) $job->dropoff_otp,
                        'message' => 'Active dropoff verification code (' . $job->status . ')',
                        'created_at' => BdTime::format($job->updated_at, 'H:i:s', 'Active'),
                    ];
                }
            }
        }

        return response()->json([
            'ok' => true,
            'enabled' => true,
            'otps' => $otps,
        ]);
    }

    /**
     * Clear stored session OTPs while keeping Sandbox Demo Mode active.
     * Route: POST /dev/sandbox-demo/clear
     */
    public function clear(Request $request)
    {
        if (!SandboxDemoService::isAuthorized($request) || !SandboxDemoService::isEnabled()) {
            abort(403, 'Sandbox Sprint Demo Mode is currently off or unauthorized.');
        }

        SandboxDemoService::clearOtps($request);

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'otps' => []])
            : back()->with('success', 'Sandbox OTP list cleared.');
    }

    /**
     * Standalone live-polling Sandbox OTP Inbox window (useful alongside bKash gateway).
     * Route: GET /dev/sandbox-demo/inbox
     */
    public function inbox(Request $request)
    {
        if (!SandboxDemoService::isAuthorized($request) || !SandboxDemoService::isEnabled()) {
            abort(403, 'Sandbox Sprint Demo Mode is currently off or unauthorized.');
        }

        return view('dev.sandbox-inbox', [
            'otps' => SandboxDemoService::getOtps(),
        ]);
    }
}
