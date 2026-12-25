<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\NotificationLog;
use App\Models\RepairRequest;
use App\Models\UserNotification;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Services\MultiChannelNotificationService;
use App\Services\NotificationHubService;
use App\Services\SmsService;
use App\Support\BdTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * FEATURE R14: Automated Multi-Channel BulkSMS, Email & In-App Notification Engine
 * ============================================================================
 * Assigned Developer: Farhan Tanvir [Student ID: 22299179] (Team Lead)
 * Sprint: Sprint 3
 * Architectural Layer: Controller (VendorNotificationController)
 * Models Touched: VendorProfile, NotificationLog, UserNotification
 * Views Rendered: vendor/alert-settings.blade.php, notifications/index.blade.php
 * ============================================================================
 */
class VendorNotificationController extends Controller
{
    /**
     * Resolve an approved vendor profile for alert settings & SMS Pro operations,
     * allowing Admin preview where specified.
     */
    private function resolveApprovedVendorOrAdminPreview(Request $request, bool $allowAdminPreview = true)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect('/login');
        }

        if ($user->role === 'admin' && $allowAdminPreview) {
            $vp = VendorProfile::with('shops')->where('user_id', $user->id)->first()
                ?? VendorProfile::with('shops')->where('verification_status', 'approved')->orderBy('id')->first()
                ?? VendorProfile::with('shops')->first();
            return $vp;
        }

        if ($user->role !== 'vendor') {
            if ($request->expectsJson()) {
                return response()->json(['status' => 'error', 'message' => 'Approved vendor account required.'], 403);
            }
            abort(403, 'Approved vendor account required.');
        }

        $vendorProfile = VendorProfile::with('shops')->where('user_id', $user->id)->first();
        if (!$vendorProfile) {
            if ($request->expectsJson()) {
                return response()->json(['status' => 'error', 'message' => 'Submit a vendor application first.'], 403);
            }
            return redirect()->route('vendor.apply');
        }

        if ($vendorProfile->verification_status !== 'approved') {
            if ($request->expectsJson()) {
                return response()->json(['status' => 'error', 'message' => 'Vendor approval is required before managing alert settings.'], 403);
            }
            return redirect()->route('vendor.onboarding')->with('warning', 'Your vendor profile must be approved by Admin first.');
        }

        return $vendorProfile;
    }

    /**
     * Vendor Multi-Channel Alert Settings & Gateway Status Console.
     * Returns HTTP 200 for approved vendors AND Admin previewers.
     * Route: GET /vendor/alert-settings
     */
    public function settings(Request $request, SmsService $smsService)
    {
        $resolved = $this->resolveApprovedVendorOrAdminPreview($request, true);
        if ($resolved !== null && !($resolved instanceof VendorProfile)) {
            return $resolved;
        }
        $user = $request->user();
        $vendorProfile = $resolved;

        $gatewayStatus = $smsService->getCreditBalance();

        $recentLogsQuery = NotificationLog::query()->orderByDesc('id');
        if ($user && $user->role !== 'admin') {
            $phoneDigits = $smsService->normalizeBangladeshiPhone((string) ($vendorProfile?->alert_phone ?: $vendorProfile?->phone ?: $user->phone ?: ''));
            $email = (string) ($user->email ?? '');
            $recentLogsQuery->where(function ($q) use ($user, $email, $phoneDigits) {
                $q->where('recipient', 'ILIKE', "user:{$user->id}%")
                  ->when($email !== '', fn ($eq) => $eq->orWhere('recipient', $email))
                  ->when($phoneDigits !== '', fn ($pq) => $pq->orWhere('recipient', 'ILIKE', "%{$phoneDigits}%"));
            });
        }

        $recentLogs = $recentLogsQuery->limit(20)->get();

        $subscriptionHistory = ($vendorProfile && Schema::hasTable('vendor_subscription_requests'))
            ? VendorSubscriptionRequest::where('vendor_profile_id', $vendorProfile->id)
                ->orderByDesc('id')
                ->limit(5)
                ->get()
            : collect();
        $pendingSubscription = $subscriptionHistory->firstWhere('status', VendorSubscriptionRequest::STATUS_PENDING);
        $latestSubscription = $subscriptionHistory->first();
        $isSmsProActive = (bool) ($vendorProfile?->hasActiveSmsLeadSubscription());
        $merchantBkash = VendorSubscriptionRequest::MERCHANT_BKASH_NUMBER;
        $monthlyPrice = VendorSubscriptionRequest::MONTHLY_PRICE_BDT;

        return view('vendor.alert-settings', compact(
            'vendorProfile',
            'gatewayStatus',
            'recentLogs',
            'subscriptionHistory',
            'pendingSubscription',
            'latestSubscription',
            'isSmsProActive',
            'merchantBkash',
            'monthlyPrice'
        ));
    }

    /**
     * Persist vendor multi-channel notification preferences & alert phone number.
     * Route: POST /vendor/alert-settings
     */
    public function updateSettings(Request $request)
    {
        $resolved = $this->resolveApprovedVendorOrAdminPreview($request, true);
        if ($resolved !== null && !($resolved instanceof VendorProfile)) {
            return $resolved;
        }
        $vendorProfile = $resolved;

        if (!$vendorProfile) {
            return redirect()->back()->with('error', 'No workshop profile found to attach notification settings.');
        }

        $validated = $request->validate([
            'alert_phone' => 'nullable|string|max:25',
            'notify_sms_enabled' => 'nullable|boolean',
            'notify_email_enabled' => 'nullable|boolean',
            'notify_in_app_enabled' => 'nullable|boolean',
            'notify_new_requests' => 'nullable|boolean',
            'notify_bid_updates' => 'nullable|boolean',
            'notify_payout_updates' => 'nullable|boolean',
        ]);

        $canUseSms = $vendorProfile->hasActiveSmsLeadSubscription();
        $wantsSms = $request->boolean('notify_sms_enabled');

        $vendorProfile->update([
            'alert_phone' => !empty($validated['alert_phone']) ? trim($validated['alert_phone']) : null,
            'notify_sms_enabled' => $canUseSms ? $wantsSms : false,
            'notify_email_enabled' => $request->boolean('notify_email_enabled'),
            'notify_in_app_enabled' => $request->boolean('notify_in_app_enabled'),
            'notify_new_requests' => $request->boolean('notify_new_requests'),
            'notify_bid_updates' => $request->boolean('notify_bid_updates'),
            'notify_payout_updates' => $request->boolean('notify_payout_updates'),
        ]);

        $redirect = redirect()->route('vendor.alert-settings')
            ->with('success', 'Multi-channel notification preferences saved.');

        if (!$canUseSms && $wantsSms) {
            $redirect->with('error', 'SMS Lead Alerts require an active Pro subscription. Submit bKash payment TrxID below to unlock SMS.');
        }

        return $redirect;
    }

    /**
     * Trigger an instant diagnostic test alert across SMS, Email, and In-App Bell.
     * Route: POST /vendor/alert-settings/test
     */
    public function sendTestAlert(Request $request, MultiChannelNotificationService $notifier, SmsService $smsService)
    {
        $resolved = $this->resolveApprovedVendorOrAdminPreview($request, true);
        if ($resolved !== null && !($resolved instanceof VendorProfile)) {
            return $resolved;
        }
        $user = $request->user();
        $vendorProfile = $resolved;
        $canSendSms = (bool) ($vendorProfile?->hasActiveSmsLeadSubscription());

        $savedPhones = array_filter([
            $vendorProfile?->alert_phone,
            $vendorProfile?->phone,
            $user->phone,
        ]);
        $normalizedSaved = array_values(array_unique(array_filter(array_map(
            fn ($p) => $smsService->normalizeBangladeshiPhone((string) $p),
            $savedPhones
        ))));

        if ($request->filled('test_phone')) {
            $rawTestPhone = trim((string) $request->input('test_phone'));
            if (!\App\Support\InputSanitizer::isValidBdPhone($rawTestPhone)) {
                if ($request->expectsJson()) {
                    return response()->json(['status' => 'error', 'message' => 'Enter a valid Bangladeshi phone number (01XXXXXXXXX).'], 422);
                }
                return back()->withErrors(['test_phone' => 'Enter a valid Bangladeshi phone number (01XXXXXXXXX).']);
            }
            $normalizedTest = $smsService->normalizeBangladeshiPhone($rawTestPhone);
            if (empty($normalizedSaved) || !in_array($normalizedTest, $normalizedSaved, true)) {
                if ($request->expectsJson()) {
                    return response()->json(['status' => 'error', 'message' => 'Test SMS alerts may only be sent to your saved vendor phone number.'], 422);
                }
                return back()->withErrors(['test_phone' => 'Test SMS alerts may only be sent to your saved vendor phone number.']);
            }
            $overridePhone = $rawTestPhone;
        } else {
            $overridePhone = $vendorProfile?->alert_phone ?: ($vendorProfile?->phone ?: $user->phone);
        }

        $result = $notifier->notifyUser(
            user: $user,
            eventType: 'VENDOR_DIAGNOSTIC_TEST',
            title: 'Multi-Channel Diagnostic Alert Verified',
            message: 'BulkSMS BD, Transactional Email, and Meramot In-App Bell dispatch pipelines responded cleanly.',
            actionUrl: '/vendor/alert-settings',
            severity: 'success',
            sendEmail: true,
            sendSms: $canSendSms,
            overridePhone: $overridePhone
        );

        if (!$canSendSms) {
            $smsMode = 'Email & In-App only (SMS Pro subscription inactive)';
        } else {
            $smsMode = !empty($result['sms']['simulated']) ? 'Sandbox Simulated SMS' : 'Live BulkSMS BD';
        }

        return redirect()
            ->route('vendor.alert-settings')
            ->with('success', "Test alert dispatched! In-App Bell + Email + {$smsMode} logged to audit trail.");
    }

    /**
     * Vendor submits manual bKash Send Money TrxID to request 30-day SMS Lead Pro subscription.
     * Route: POST /vendor/alert-settings/subscribe
     */
    public function submitSmsSubscription(Request $request, SmsService $smsService)
    {
        $resolved = $this->resolveApprovedVendorOrAdminPreview($request, false);
        if (!$resolved instanceof VendorProfile) {
            return $resolved;
        }
        $vendorProfile = $resolved;

        if ($vendorProfile->hasActiveSmsLeadSubscription()) {
            return redirect()->route('vendor.alert-settings')
                ->with('success', 'Your SMS Lead Pro subscription is already active until ' . BdTime::format($vendorProfile->sms_lead_subscription_expires_at, 'M d, Y') . '.');
        }

        $alreadyPending = VendorSubscriptionRequest::where('vendor_profile_id', $vendorProfile->id)
            ->where('status', VendorSubscriptionRequest::STATUS_PENDING)
            ->exists();
        if ($alreadyPending) {
            return redirect()->route('vendor.alert-settings')
                ->with('error', 'You already have a pending SMS Lead Pro subscription application awaiting Admin review.');
        }

        $validated = $request->validate([
            'sender_phone' => 'required|string|max:25',
            'transaction_id' => ['required', 'string', 'min:6', 'max:40', 'regex:/^[A-Za-z0-9\-_]+$/'],
        ], [
            'transaction_id.regex' => 'Transaction ID may only contain letters, numbers, hyphens, or underscores.',
        ]);

        $normalizedDigits = $smsService->normalizeBangladeshiPhone((string) $validated['sender_phone']);
        if (!preg_match('/^8801[3-9]\d{8}$/', $normalizedDigits)) {
            return redirect()->route('vendor.alert-settings')
                ->withErrors(['sender_phone' => 'Enter a valid 11-digit Bangladeshi bKash number (01XXXXXXXXX).'])
                ->withInput();
        }
        $displayPhone = substr($normalizedDigits, 2);
        $cleanTrxId = strtoupper(trim((string) $validated['transaction_id']));

        $duplicateTrx = VendorSubscriptionRequest::whereRaw('UPPER(COALESCE(transaction_id, \'\')) = ?', [$cleanTrxId])
            ->whereIn('status', [
                VendorSubscriptionRequest::STATUS_PENDING,
                VendorSubscriptionRequest::STATUS_APPROVED,
                VendorSubscriptionRequest::STATUS_REVOKED,
            ])
            ->exists();
        if ($duplicateTrx) {
            return redirect()->route('vendor.alert-settings')
                ->withErrors(['transaction_id' => 'This bKash Transaction ID has already been submitted or verified.'])
                ->withInput();
        }

        $sub = VendorSubscriptionRequest::create([
            'vendor_profile_id' => $vendorProfile->id,
            'plan_code' => VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY,
            'amount_bdt' => VendorSubscriptionRequest::MONTHLY_PRICE_BDT,
            'duration_days' => VendorSubscriptionRequest::DEFAULT_DURATION_DAYS,
            'payment_channel' => VendorSubscriptionRequest::CHANNEL_BKASH_MANUAL,
            'merchant_number' => VendorSubscriptionRequest::MERCHANT_BKASH_NUMBER,
            'sender_phone' => $displayPhone,
            'transaction_id' => $cleanTrxId,
            'status' => VendorSubscriptionRequest::STATUS_PENDING,
        ]);

        try {
            app(NotificationHubService::class)->notifyAdmins(
                sourceKey: 'vendor_applications',
                type: 'VENDOR_SMS_SUBSCRIPTION_PENDING',
                title: 'New SMS Lead Pro Subscription Application',
                message: "{$vendorProfile->canonical_brand_name} submitted bKash TrxID {$cleanTrxId} (৳" . number_format((float) $sub->amount_bdt, 0) . ') for verification.',
                actionUrl: '/admin/vendors/pending',
                severity: 'info',
                meta: [
                    'vendor_profile_id' => $vendorProfile->id,
                    'subscription_request_id' => $sub->id,
                    'transaction_id' => $cleanTrxId,
                ],
            );
        } catch (\Throwable $e) {
            // Non-blocking admin bell notification
        }

        return redirect()->route('vendor.alert-settings')
            ->with('success', "Subscription request submitted (TrxID: {$cleanTrxId}). Admin will verify your bKash payment shortly.");
    }

    /**
     * Admin approves a pending vendor SMS Lead Pro subscription request.
     * Route: POST /admin/vendor-subscriptions/{id}/approve
     */
    public function adminApproveSubscription(Request $request, int $id, MultiChannelNotificationService $notifier)
    {
        $admin = $request->user();
        if (!$admin || $admin->role !== 'admin') {
            abort(403);
        }

        $sub = VendorSubscriptionRequest::with('vendorProfile.user')->findOrFail($id);
        if ($sub->status !== VendorSubscriptionRequest::STATUS_PENDING) {
            return redirect()->back()->with('error', 'This subscription request has already been processed.');
        }

        $note = trim((string) $request->input('admin_note', 'Verified bKash TrxID payment'));

        $expiresAt = DB::transaction(function () use ($sub, $admin, $note, $request) {
            $profile = VendorProfile::where('id', $sub->vendor_profile_id)->lockForUpdate()->firstOrFail();
            $baseStart = $profile->hasActiveSmsLeadSubscription()
                ? $profile->sms_lead_subscription_expires_at->copy()
                : now();
            $expiry = $baseStart->addDays((int) ($sub->duration_days ?: VendorSubscriptionRequest::DEFAULT_DURATION_DAYS));

            $sub->update([
                'status' => VendorSubscriptionRequest::STATUS_APPROVED,
                'starts_at' => now(),
                'expires_at' => $expiry,
                'reviewed_by_admin_id' => $admin->id,
                'reviewed_at' => now(),
                'admin_note' => $note !== '' ? $note : null,
            ]);

            $profile->update([
                'sms_lead_subscription_expires_at' => $expiry,
                'sms_lead_plan_code' => $sub->plan_code,
                'notify_sms_enabled' => true,
            ]);

            AuditLog::create([
                'actor_id' => $admin->id,
                'action' => 'vendor_sms_subscription_approved',
                'target_resource' => "vendor_subscription_requests:{$sub->id}",
                'payload_after' => [
                    'vendor_profile_id' => $profile->id,
                    'transaction_id' => $sub->transaction_id,
                    'expires_at' => $expiry->toIso8601String(),
                ],
                'ip_address' => $request->ip() ?? '127.0.0.1',
            ]);

            return $expiry;
        });

        if ($sub->vendorProfile?->user) {
            $notifier->notifyUser(
                user: $sub->vendorProfile->user,
                eventType: 'SMS_PRO_SUBSCRIPTION_APPROVED',
                title: 'SMS Lead Pro Activated (30 Days)',
                message: "Your bKash TrxID {$sub->transaction_id} was verified. Real-time SMS repair lead alerts are active until " . BdTime::format($expiresAt, 'M d, Y') . '.',
                actionUrl: '/vendor/alert-settings',
                severity: 'success',
                sendEmail: true,
                sendSms: false
            );
        }

        return redirect()->back()->with('success', "Approved SMS Lead Pro for {$sub->vendorProfile->canonical_brand_name} (active until " . BdTime::format($expiresAt, 'M d, Y') . ').');
    }

    /**
     * Admin rejects a pending vendor SMS Lead Pro subscription request.
     * Route: POST /admin/vendor-subscriptions/{id}/reject
     */
    public function adminRejectSubscription(Request $request, int $id, MultiChannelNotificationService $notifier)
    {
        $admin = $request->user();
        if (!$admin || $admin->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'admin_note' => 'nullable|string|max:400',
        ]);

        $sub = VendorSubscriptionRequest::with('vendorProfile.user')->findOrFail($id);
        if ($sub->status !== VendorSubscriptionRequest::STATUS_PENDING) {
            return redirect()->back()->with('error', 'This subscription request has already been processed.');
        }

        $reason = trim((string) ($validated['admin_note'] ?? '')) ?: 'Transaction ID could not be verified against bKash merchant statement.';

        DB::transaction(function () use ($sub, $admin, $reason, $request) {
            $sub->update([
                'status' => VendorSubscriptionRequest::STATUS_REJECTED,
                'reviewed_by_admin_id' => $admin->id,
                'reviewed_at' => now(),
                'admin_note' => $reason,
            ]);

            AuditLog::create([
                'actor_id' => $admin->id,
                'action' => 'vendor_sms_subscription_rejected',
                'target_resource' => "vendor_subscription_requests:{$sub->id}",
                'payload_after' => [
                    'vendor_profile_id' => $sub->vendor_profile_id,
                    'transaction_id' => $sub->transaction_id,
                    'reason' => $reason,
                ],
                'ip_address' => $request->ip() ?? '127.0.0.1',
            ]);
        });

        if ($sub->vendorProfile?->user) {
            $notifier->notifyUser(
                user: $sub->vendorProfile->user,
                eventType: 'SMS_PRO_SUBSCRIPTION_REJECTED',
                title: 'SMS Lead Pro Application Rejected',
                message: "Your subscription request (TrxID: {$sub->transaction_id}) was declined: {$reason}",
                actionUrl: '/vendor/alert-settings',
                severity: 'warning',
                sendEmail: true,
                sendSms: false
            );
        }

        return redirect()->back()->with('success', "Rejected SMS subscription request (TrxID: {$sub->transaction_id}).");
    }

    /**
     * Admin manual demo override: Grant (30d) or Revoke SMS Lead Pro for any approved vendor.
     * Route: POST /admin/vendors/{vendorProfileId}/sms-pro-toggle
     */
    public function adminToggleVendorSmsPro(Request $request, int $vendorProfileId, MultiChannelNotificationService $notifier)
    {
        $admin = $request->user();
        if (!$admin || $admin->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'action' => 'required|in:grant,revoke',
            'days' => 'nullable|integer|min:1|max:365',
            'note' => 'nullable|string|max:300',
        ]);

        $profile = VendorProfile::with('user')->findOrFail($vendorProfileId);
        $isGrant = $validated['action'] === 'grant';
        $days = (int) ($validated['days'] ?? VendorSubscriptionRequest::DEFAULT_DURATION_DAYS);
        $note = trim((string) ($validated['note'] ?? '')) ?: ($isGrant ? 'Granted by Admin' : 'Revoked by Admin');

        $expiry = DB::transaction(function () use ($profile, $isGrant, $days, $note, $admin, $request) {
            if ($isGrant) {
                $startsAt = now();
                $expiry = now()->addDays($days);

                $profile->update([
                    'sms_lead_subscription_expires_at' => $expiry,
                    'sms_lead_plan_code' => VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY,
                    'notify_sms_enabled' => true,
                ]);

                VendorSubscriptionRequest::create([
                    'vendor_profile_id' => $profile->id,
                    'plan_code' => VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY,
                    'amount_bdt' => 0.00,
                    'duration_days' => $days,
                    'payment_channel' => VendorSubscriptionRequest::CHANNEL_ADMIN_GRANT,
                    'merchant_number' => null,
                    'sender_phone' => null,
                    'transaction_id' => 'ADMIN-GRANT-' . strtoupper(substr(md5($profile->id . microtime(true)), 0, 8)),
                    'status' => VendorSubscriptionRequest::STATUS_APPROVED,
                    'starts_at' => $startsAt,
                    'expires_at' => $expiry,
                    'reviewed_by_admin_id' => $admin->id,
                    'reviewed_at' => now(),
                    'admin_note' => $note,
                ]);

                AuditLog::create([
                    'actor_id' => $admin->id,
                    'action' => 'vendor_sms_pro_granted',
                    'target_resource' => "vendor_profiles:{$profile->id}",
                    'payload_after' => ['expires_at' => $expiry->toIso8601String(), 'note' => $note],
                    'ip_address' => $request->ip() ?? '127.0.0.1',
                ]);

                return $expiry;
            }

            $profile->update([
                'sms_lead_subscription_expires_at' => null,
                'sms_lead_plan_code' => null,
                'notify_sms_enabled' => false,
            ]);

            VendorSubscriptionRequest::where('vendor_profile_id', $profile->id)
                ->where('status', VendorSubscriptionRequest::STATUS_APPROVED)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->update([
                    'status' => VendorSubscriptionRequest::STATUS_REVOKED,
                    'reviewed_by_admin_id' => $admin->id,
                    'reviewed_at' => now(),
                    'admin_note' => $note,
                ]);

            AuditLog::create([
                'actor_id' => $admin->id,
                'action' => 'vendor_sms_pro_revoked',
                'target_resource' => "vendor_profiles:{$profile->id}",
                'payload_after' => ['note' => $note],
                'ip_address' => $request->ip() ?? '127.0.0.1',
            ]);

            return null;
        });

        if ($profile->user) {
            $notifier->notifyUser(
                user: $profile->user,
                eventType: $isGrant ? 'SMS_PRO_SUBSCRIPTION_APPROVED' : 'SMS_PRO_SUBSCRIPTION_REVOKED',
                title: $isGrant ? "SMS Lead Pro Activated ({$days} Days)" : 'SMS Lead Pro Deactivated',
                message: $isGrant
                    ? "Admin enabled SMS Lead Pro on your workshop until " . BdTime::format($expiry, 'M d, Y') . '.'
                    : "Admin deactivated your SMS Lead Pro access ({$note}). Email & In-App alerts remain active.",
                actionUrl: '/vendor/alert-settings',
                severity: $isGrant ? 'success' : 'warning',
                sendEmail: true,
                sendSms: false
            );
        }

        return redirect()->back()->with(
            'success',
            $isGrant
                ? "Granted {$days}-day SMS Lead Pro to {$profile->canonical_brand_name}."
                : "Revoked SMS Lead Pro for {$profile->canonical_brand_name}."
        );
    }

    /**
     * Unified In-App & Multi-Channel Notification Center for all authenticated users.
     * Route: GET /notifications
     */
    public function notificationCenter(Request $request, NotificationHubService $hub)
    {
        $user = $request->user();
        if (!$user) {
            return redirect('/login');
        }

        if ($request->boolean('mark_all_read')) {
            Notification::where('user_id', $user->id)
                ->visible()
                ->where('is_read', false)
                ->update(['is_read' => true, 'read_at' => now(), 'popup_shown_at' => now()]);
        }

        $channelFilter = strtoupper((string) $request->query('filter', 'ALL'));
        $sourceFilter = trim((string) $request->query('source', ''));

        $notificationsQuery = Notification::where('user_id', $user->id)
            ->visible()
            ->excludingMutedFor($user)
            ->orderByDesc('id');

        if ($channelFilter === 'UNREAD') {
            $notificationsQuery->where('is_read', false);
        }
        if ($sourceFilter !== '') {
            $notificationsQuery->where('source_key', $sourceFilter);
        }

        $notifications = $notificationsQuery->paginate(15)->withQueryString();
        $unreadCount = Notification::where('user_id', $user->id)
            ->visible()
            ->excludingMutedFor($user)
            ->where('is_read', false)
            ->count();

        $feedMeta = $hub->buildFeedPayload($user, 'all', 1);
        $sources = $feedMeta['sources'] ?? [];
        $entityMutes = $feedMeta['entity_mutes'] ?? [];

        return view('notifications.index', compact(
            'notifications',
            'unreadCount',
            'channelFilter',
            'sourceFilter',
            'sources',
            'entityMutes'
        ));
    }

    /**
     * Dispatch SMS, Email & In-App alerts when a new repair bidding opportunity is published.
     * Route: POST /api/requests/{requestId}/notify-vendors
     */
    public function dispatchBiddingAlert(
        Request $request,
        $repairRequestId,
        MultiChannelNotificationService $notifier
    ) {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $repairRequest = RepairRequest::find($repairRequestId);
        if (!$repairRequest) {
            return response()->json([
                'status' => 'error',
                'message' => 'Repair request not found.',
            ], 404);
        }

        if ($user->role !== 'admin' && (int) $repairRequest->customer_id !== (int) $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to dispatch vendor alerts for this repair request.',
            ], 403);
        }

        if ($repairRequest->status !== 'BIDDING') {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor alerts can only be dispatched for repair requests in BIDDING status.',
            ], 422);
        }

        $dispatchedCount = $notifier->notifyVendorsOfNewRequest($repairRequest);

        return response()->json([
            'status' => 'success',
            'message' => "Multi-channel alerts dispatched to {$dispatchedCount} matching workshop(s).",
            'repair_request_id' => (int) $repairRequest->id,
            'vendors_notified' => $dispatchedCount,
        ]);
    }
}
