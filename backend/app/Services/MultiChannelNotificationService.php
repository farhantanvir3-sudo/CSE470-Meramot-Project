<?php

namespace App\Services;

use App\Models\Order;
use App\Models\RepairRequest;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Feature R14: Multi-Channel Marketplace Notification Dispatcher
 * ============================================================================
 * Assigned Developer: Farhan Tanvir [Student ID: 22299179] (Team Lead)
 * Dispatches synchronized alerts across:
 *   1. In-App Notification Bell (`user_notifications` + `notification_logs[IN_APP]`)
 *   2. Transactional Email (`GmailApiService` -> `notification_logs[EMAIL]`)
 *   3. BulkSMS BD Gateway (`SmsService` -> `notification_logs[SMS]`)
 * Automatically simulates Email/SMS for synthetic demo accounts so live carrier
 * credits and Gmail reputation are never wasted during testing or demos.
 * ============================================================================
 */
class MultiChannelNotificationService
{
    public function __construct(
        protected SmsService $smsService,
        protected GmailApiService $gmailService
    ) {
    }

    public function isSyntheticDemoEmail(?string $email): bool
    {
        $lower = strtolower(trim((string) $email));
        if ($lower === '') {
            return true;
        }

        foreach (['@meramot.demo', '@meramotbd.com', '@example.com', '@example.org', '@test.local'] as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dispatch a unified multi-channel alert to a specific user honoring preferences.
     */
    public function notifyUser(
        User $user,
        string $eventType,
        string $title,
        string $message,
        ?string $actionUrl = null,
        ?int $repairRequestId = null,
        ?int $deliveryJobId = null,
        string $severity = 'info',
        bool $sendEmail = true,
        bool $sendSms = true,
        ?string $overridePhone = null,
        ?string $sourceKey = null,
        ?string $sourceLabel = null,
        ?int $orderId = null,
        ?int $trackingId = null,
        ?string $sourceEntityType = null,
        ?int $sourceEntityId = null,
        array $meta = []
    ): array {
        $vendorProfile = $user->role === 'vendor'
            ? VendorProfile::where('user_id', $user->id)->first()
            : null;

        [$inferredKey, $inferredLabel] = NotificationHubService::inferSourceMetadata($eventType, $user->role);
        $resolvedSourceKey = $sourceKey ?: $inferredKey;
        $resolvedSourceLabel = $sourceLabel ?: $inferredLabel;
        $entityKey = ($sourceEntityType && $sourceEntityId) ? "{$sourceEntityType}:{$sourceEntityId}" : null;
        $isSourceMuted = NotificationHubService::isMutedForUser($user, $resolvedSourceKey, $entityKey);

        if (!$orderId && $repairRequestId && Schema::hasTable('orders')) {
            $orderId = Order::where('repair_request_id', $repairRequestId)->value('id');
        }

        $inAppEnabled = $vendorProfile ? (bool) ($vendorProfile->notify_in_app_enabled ?? true) : true;
        $vendorEventAllowed = true;
        if ($vendorProfile) {
            if ($eventType === 'NEW_REPAIR_REQUEST') {
                $vendorEventAllowed = (bool) ($vendorProfile->notify_new_requests ?? true);
            } elseif (in_array($eventType, ['BID_ACCEPTED', 'FINAL_QUOTE_APPROVED'], true)) {
                $vendorEventAllowed = (bool) ($vendorProfile->notify_bid_updates ?? true);
            } elseif ($eventType === 'PAYOUT_DISBURSED') {
                $vendorEventAllowed = (bool) ($vendorProfile->notify_payout_updates ?? true);
            }
        }
        $smsLeadProAllowed = (!$vendorProfile || $eventType !== 'NEW_REPAIR_REQUEST' || $vendorProfile->hasActiveSmsLeadSubscription());

        $emailEnabled = !$isSourceMuted && $sendEmail && $vendorEventAllowed && ($vendorProfile ? (bool) ($vendorProfile->notify_email_enabled ?? true) : true);
        $smsEnabled = !$isSourceMuted
            && $sendSms
            && $vendorEventAllowed
            && $smsLeadProAllowed
            && ($vendorProfile ? (bool) ($vendorProfile->notify_sms_enabled ?? true) : true);

        $results = [
            'in_app' => false,
            'email' => ['sent' => false, 'simulated' => false],
            'sms' => ['sent' => false, 'simulated' => false],
            'muted' => $isSourceMuted,
        ];

        // 1. In-App Notification Bell + Audit Log
        if ($inAppEnabled) {
            try {
                if (Schema::hasTable('user_notifications')) {
                    app(NotificationHubService::class)->notify($user, [
                        'type' => $eventType,
                        'source_key' => $resolvedSourceKey,
                        'source_label' => $resolvedSourceLabel,
                        'source_entity_type' => $sourceEntityType,
                        'source_entity_id' => $sourceEntityId,
                        'order_id' => $orderId,
                        'tracking_id' => $trackingId,
                        'severity' => $severity,
                        'title' => $title,
                        'message' => $message,
                        'action_url' => $actionUrl,
                        'meta' => $meta ?: null,
                    ]);
                }

                $this->recordLogRow(
                    channel: 'IN_APP',
                    recipient: 'user:' . $user->id . ' (' . ($user->email ?? $user->name) . ')',
                    subject: $title,
                    body: $message,
                    provider: 'MeramotBell',
                    providerRef: 'INAPP-' . strtoupper(substr(md5($user->id . $eventType . microtime(true)), 0, 10)),
                    status: 'SENT',
                    repairRequestId: $repairRequestId,
                    deliveryJobId: $deliveryJobId
                );

                $results['in_app'] = true;
            } catch (\Throwable $e) {
                Log::warning('[MultiChannelNotificationService] In-App notification failed: ' . $e->getMessage());
            }
        }

        // 2. Email Channel
        $email = trim((string) ($user->email ?? ''));
        if ($emailEnabled && $email !== '') {
            if (app()->environment('testing') || $this->isSyntheticDemoEmail($email)) {
                $simRef = 'SIM-EMAIL-' . strtoupper(substr(md5($email . $eventType . microtime(true)), 0, 10));
                $this->recordLogRow(
                    channel: 'EMAIL',
                    recipient: $email,
                    subject: 'Meramot — ' . $title,
                    body: $message,
                    provider: 'GmailAPI (Simulated)',
                    providerRef: $simRef,
                    status: 'SENT',
                    repairRequestId: $repairRequestId,
                    deliveryJobId: $deliveryJobId
                );
                $results['email'] = ['sent' => true, 'simulated' => true, 'provider_ref' => $simRef];
            } else {
                $fullUrl = $actionUrl
                    ? (str_starts_with($actionUrl, 'http')
                        ? $actionUrl
                        : rtrim((string) config('app.url', 'http://127.0.0.1:8000'), '/') . '/' . ltrim($actionUrl, '/'))
                    : null;

                $ctaHtml = $fullUrl
                    ? '<div style="margin: 22px 0; text-align: center;"><a href="' . e($fullUrl) . '" style="background-color: #214c34; color: #ffffff; padding: 11px 24px; text-decoration: none; border-radius: 999px; font-weight: bold; display: inline-block;">Open in Meramot</a></div>'
                    : '';

                $html = '
                    <div style="font-family: Arial, sans-serif; color: #173626; line-height: 1.65; max-width: 580px; margin: 0 auto; padding: 24px; border: 1px solid #D7E2D2; border-radius: 16px; background: #ffffff;">
                        <h2 style="color: #214c34; margin-top: 0;">' . e($title) . '</h2>
                        <p>Hello <strong>' . e($user->name ?? 'Meramot Member') . '</strong>,</p>
                        <p>' . nl2br(e($message)) . '</p>
                        ' . $ctaHtml . '
                        <p style="margin-top: 18px; font-size: 11px; color: #7a8a80; border-top: 1px solid #e5ede2; padding-top: 12px;">Automated Meramot Marketplace Notification</p>
                    </div>
                ';

                $mailResp = $this->gmailService->sendEmail(
                    $email,
                    'Meramot — ' . $title,
                    $html,
                    $repairRequestId,
                    $deliveryJobId
                );
                $results['email'] = [
                    'sent' => (bool) ($mailResp['ok'] ?? false),
                    'simulated' => false,
                    'provider_ref' => $mailResp['message_id'] ?? null,
                ];
            }
        }

        // 3. SMS Channel (BulkSMS BD with automatic sandbox protection for demo users/numbers)
        $targetPhone = trim((string) ($overridePhone ?? ($vendorProfile->alert_phone ?? null) ?? ($user->phone ?? '')));
        if ($smsEnabled && $targetPhone !== '') {
            $forceSim = $this->isSyntheticDemoEmail($email);
            $smsBody = 'Meramot: ' . mb_substr($title . ' - ' . $message, 0, 145);
            $smsResp = $this->smsService->sendSms(
                $targetPhone,
                $smsBody,
                $eventType,
                $repairRequestId,
                $deliveryJobId,
                $forceSim
            );
            $results['sms'] = $smsResp;
        }

        return $results;
    }

    /**
     * Feature R14: Score & filter approved workshops so only relevant repair vendors are alerted.
     *
     * @return \Illuminate\Support\Collection<int, array{vendor: VendorProfile, score: float, is_direct: bool}>
     */
    public function findRelevantVendorsForRequest(RepairRequest $repairRequest, int $maxVendors = 5): \Illuminate\Support\Collection
    {
        if (!empty($repairRequest->requested_shop_id)) {
            $directVendors = VendorProfile::with(['user', 'shops.services'])
                ->whereRaw("LOWER(COALESCE(verification_status, '')) = 'approved'")
                ->where(function ($q) {
                    $q->whereNull('notify_new_requests')->orWhere('notify_new_requests', true);
                })
                ->whereHas('shops', fn ($sq) => $sq->where('id', (int) $repairRequest->requested_shop_id))
                ->get();

            return $directVendors
                ->filter(fn (VendorProfile $v) => (bool) $v->user)
                ->map(fn (VendorProfile $v) => [
                    'vendor' => $v,
                    'score' => 100.0,
                    'is_direct' => true,
                ])
                ->values();
        }

        $candidates = VendorProfile::with(['user', 'shops.services'])
            ->whereRaw("LOWER(COALESCE(verification_status, '')) = 'approved'")
            ->where(function ($q) {
                $q->whereNull('notify_new_requests')->orWhere('notify_new_requests', true);
            })
            ->get();

        $requestFamily = $this->extractDeviceFamilies((string) ($repairRequest->device_type ?? ''))[0]
            ?? $this->extractDeviceFamilies(trim(($repairRequest->brand ?? '') . ' ' . ($repairRequest->model_name ?? '') . ' ' . ($repairRequest->title ?? '')))[0]
            ?? null;
        $requestBrand = strtolower(trim((string) ($repairRequest->brand ?? '')));
        $issueKeywords = $this->extractIssueKeywords(
            trim(($repairRequest->issue_category ?? '') . ' ' . ($repairRequest->problem ?? '') . ' ' . ($repairRequest->title ?? '') . ' ' . ($repairRequest->description ?? ''))
        );

        $addressText = strtolower(trim(($repairRequest->pickup_address ?? '') . ' ' . ($repairRequest->dropoff_address ?? '')));
        $customerCity = $this->extractNormalizedCity($addressText);
        $requiresCourier = strtoupper((string) ($repairRequest->pickup_method ?? '')) === 'COURIER'
            || (bool) $repairRequest->preferred_pickup;

        $scored = collect();

        foreach ($candidates as $vendor) {
            if (!$vendor->user) {
                continue;
            }

            // Hard exclusion 1: Pure spare-parts wholesaler (does not offer repair services)
            if (!$vendor->in_shop_repair && !$vendor->courier_pickup && $vendor->spare_parts) {
                continue;
            }

            $activeShops = $vendor->shops->filter(fn ($s) => ($s->is_active ?? true) !== false);
            if ($vendor->shops->isNotEmpty() && $activeShops->isEmpty()) {
                continue;
            }

            // Hard exclusion 2: Courier pickup requirement mismatch
            $supportsCourier = (bool) $vendor->courier_pickup
                || $activeShops->contains(fn ($s) => (bool) $s->supports_pickup);
            if ($requiresCourier && !$supportsCourier) {
                continue;
            }

            // Hard exclusion 3: City mismatch
            $vendorCities = collect([$vendor->city])
                ->merge($activeShops->pluck('city'))
                ->map(fn ($c) => $this->normalizeCityName((string) $c))
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($customerCity !== null && $vendorCities !== [] && !in_array($customerCity, $vendorCities, true)) {
                continue;
            }

            // Hard exclusion 4: Category / device family mismatch
            $rawTags = [];
            foreach ([$vendor->categories, $vendor->specialties] as $tagList) {
                foreach ((array) $tagList as $t) {
                    $rawTags[] = (string) $t;
                }
            }
            foreach ($activeShops as $shop) {
                foreach ([$shop->categories, $shop->specialties] as $tagList) {
                    foreach ((array) $tagList as $t) {
                        $rawTags[] = (string) $t;
                    }
                }
                foreach ($shop->services as $svc) {
                    $rawTags[] = (string) ($svc->category ?? '');
                    $rawTags[] = (string) ($svc->name ?? '');
                }
            }

            $vendorHaystack = strtolower(implode(' ', array_filter($rawTags)));
            $vendorFamilies = $this->extractDeviceFamilies($vendorHaystack);
            $hasGeneralTag = str_contains($vendorHaystack, 'all device') || str_contains($vendorHaystack, 'general repair');
            $brandMatched = $requestBrand !== '' && strlen($requestBrand) >= 2 && str_contains($vendorHaystack, $requestBrand);

            if ($requestFamily !== null && $vendorFamilies !== [] && !in_array($requestFamily, $vendorFamilies, true) && !$hasGeneralTag && !$brandMatched) {
                continue;
            }

            // Compute weighted relevance score
            $score = 0.0;
            if ($requestFamily !== null && in_array($requestFamily, $vendorFamilies, true)) {
                $score += 40.0;
            } elseif ($requestFamily !== null && $hasGeneralTag) {
                $score += 20.0;
            }

            if ($brandMatched) {
                $score += 15.0;
            } else {
                foreach ($issueKeywords as $kw) {
                    if (str_contains($vendorHaystack, $kw)) {
                        $score += 15.0;
                        break;
                    }
                }
            }

            if ($customerCity !== null && in_array($customerCity, $vendorCities, true)) {
                $score += 35.0;
            }

            if ($addressText !== '') {
                $vendorAreas = collect([$vendor->area])
                    ->merge($activeShops->pluck('area'))
                    ->map(fn ($a) => strtolower(trim((string) $a)))
                    ->filter(fn ($a) => strlen($a) >= 3)
                    ->unique();

                foreach ($vendorAreas as $areaToken) {
                    if (str_contains($addressText, $areaToken)) {
                        $score += 30.0;
                        break;
                    }
                }
            }

            if ($requiresCourier ? $supportsCourier : (bool) ($vendor->in_shop_repair || $activeShops->contains(fn ($s) => (bool) $s->supports_onsite_repair))) {
                $score += 10.0;
            }

            $score += round(min(5.0, max(0.0, (float) ($vendor->rating ?? 0))) * 2.0, 2);

            $minThreshold = ($customerCity !== null || $requestFamily !== null) ? 40.0 : 15.0;
            if ($score < $minThreshold) {
                continue;
            }

            $scored->push([
                'vendor' => $vendor,
                'score' => $score,
                'is_direct' => false,
            ]);
        }

        return $scored
            ->sort(function (array $a, array $b) {
                if ($a['score'] !== $b['score']) {
                    return $b['score'] <=> $a['score'];
                }
                return ((float) ($b['vendor']->rating ?? 0)) <=> ((float) ($a['vendor']->rating ?? 0));
            })
            ->take($maxVendors)
            ->values();
    }

    /**
     * Feature R14: Broadcast a newly created repair request to relevant approved workshops.
     * Email & In-App Bell are free for all matched vendors; BulkSMS BD fires only for Pro subscribers.
     */
    public function notifyVendorsOfNewRequest(RepairRequest $repairRequest, int $maxVendors = 5): int
    {
        try {
            $matched = $this->findRelevantVendorsForRequest($repairRequest, $maxVendors);
            $dispatched = 0;

            $deviceSummary = trim(($repairRequest->brand ? $repairRequest->brand . ' ' : '') . ($repairRequest->model_name ?? $repairRequest->device_type ?? 'Device'));
            $areaText = $repairRequest->pickup_address ?: 'Dhaka';
            $refCode = $repairRequest->id;

            $proLivePhones = [];
            $proSimPhones = [];

            foreach ($matched as $entry) {
                /** @var VendorProfile $vendor */
                $vendor = $entry['vendor'];
                $vendorUser = $vendor->user;
                if (!$vendorUser) {
                    continue;
                }

                $leadTitle = "New Repair Lead #{$refCode}";
                $leadMessage = "{$deviceSummary} ({$repairRequest->device_type}) at {$areaText} is open for estimates. Review AI fault triage and submit your quote.";

                // Always send free In-App Bell + Transactional Email to matched relevant vendors
                $this->notifyUser(
                    user: $vendorUser,
                    eventType: 'NEW_REPAIR_REQUEST',
                    title: $leadTitle,
                    message: $leadMessage,
                    actionUrl: "/vendor/request-details/{$repairRequest->id}",
                    repairRequestId: $repairRequest->id,
                    severity: 'info',
                    sendEmail: true,
                    sendSms: false,
                    overridePhone: $vendor->alert_phone ?: $vendor->phone,
                    sourceKey: 'incoming_orders',
                    sourceLabel: 'Incoming Orders'
                );
                $dispatched++;

                // Queue SMS only for active Pro SMS Lead subscribers with SMS enabled & unmuted incoming_orders
                $isProEligible = $vendor->hasActiveSmsLeadSubscription()
                    && (bool) $vendor->notify_sms_enabled
                    && ($vendor->notify_new_requests ?? true)
                    && !NotificationHubService::isMutedForUser($vendorUser, 'incoming_orders', null);

                if ($isProEligible) {
                    $targetPhone = trim((string) ($vendor->alert_phone ?: $vendor->phone ?: $vendorUser->phone ?: ''));
                    if ($targetPhone !== '') {
                        if ($this->isSyntheticDemoEmail($vendorUser->email)) {
                            $proSimPhones[] = $targetPhone;
                        } else {
                            $proLivePhones[] = $targetPhone;
                        }
                    }
                }
            }

            $smsText = "Meramot: New Lead #{$refCode} - {$deviceSummary} at {$areaText}. Submit your quote in Vendor Portal.";
            $smsText = mb_substr($smsText, 0, 155);

            if ($proLivePhones !== []) {
                $this->smsService->sendBulkSms(
                    phones: $proLivePhones,
                    message: $smsText,
                    eventKey: 'NEW_REPAIR_REQUEST',
                    repairRequestId: $repairRequest->id,
                    forceSimulate: false
                );
            }

            if ($proSimPhones !== []) {
                $this->smsService->sendBulkSms(
                    phones: $proSimPhones,
                    message: $smsText,
                    eventKey: 'NEW_REPAIR_REQUEST',
                    repairRequestId: $repairRequest->id,
                    forceSimulate: true
                );
            }

            try {
                app(RealtimeBroadcastService::class)->trigger(
                    'private-role.vendors',
                    'lead.created',
                    [
                        'repair_request_id' => (int) $repairRequest->id,
                        'device_summary' => $deviceSummary,
                        'area' => $areaText,
                        'created_at' => now()->toIso8601String(),
                    ]
                );
            } catch (\Throwable $e) {
                // Never break request dispatch if real-time broadcast fails.
            }

            return $dispatched;
        } catch (\Throwable $e) {
            Log::warning('[MultiChannelNotificationService] notifyVendorsOfNewRequest failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * @return list<string>
     */
    private function extractDeviceFamilies(string $text): array
    {
        $lower = strtolower($text);
        if (trim($lower) === '') {
            return [];
        }

        $familyPatterns = [
            'phone' => ['phone', 'mobile', 'iphone', 'smartphone', 'android', 'galaxy', 'pixel', 'xiaomi', 'redmi', 'oneplus', 'oppo', 'vivo', 'realme', 'huawei', 'poco'],
            'laptop' => ['laptop', 'macbook', 'notebook', 'thinkpad', 'ultrabook', 'chromebook', 'ideapad', 'vivobook', 'pavilion', 'inspiron'],
            'desktop' => ['desktop', 'computer', 'imac', 'workstation', 'cpu'],
            'tablet' => ['tablet', 'ipad', 'galaxy tab', 'tab '],
            'console' => ['console', 'playstation', 'ps5', 'ps4', 'xbox', 'nintendo', 'switch', 'controller'],
            'smartwatch' => ['smartwatch', 'apple watch', 'watch', 'wearable'],
            'printer' => ['printer', 'scanner'],
            'audio' => ['headphone', 'earbud', 'airpod', 'speaker', 'audio'],
            'camera' => ['camera', 'dslr', 'mirrorless', 'lens'],
            'appliance' => ['air conditioner', 'fridge', 'refrigerator', 'washing machine', 'microwave', 'television'],
        ];

        $shortRegexPatterns = [
            'desktop' => '/\bpc\b/i',
            'appliance' => '/\b(ac|tv)\b/i',
        ];

        $matched = [];
        foreach ($familyPatterns as $family => $terms) {
            foreach ($terms as $term) {
                if (str_contains($lower, $term)) {
                    $matched[] = $family;
                    break;
                }
            }
        }

        foreach ($shortRegexPatterns as $family => $pattern) {
            if (!in_array($family, $matched, true) && preg_match($pattern, $lower) === 1) {
                $matched[] = $family;
            }
        }

        return array_values(array_unique($matched));
    }

    private function extractNormalizedCity(string $addressText): ?string
    {
        $lower = strtolower($addressText);
        if ($lower === '') {
            return null;
        }

        $cityAliases = [
            'dhaka' => 'dhaka',
            'chattogram' => 'chattogram',
            'chittagong' => 'chattogram',
            'sylhet' => 'sylhet',
            'rajshahi' => 'rajshahi',
            'khulna' => 'khulna',
            'barishal' => 'barishal',
            'barisal' => 'barishal',
            'rangpur' => 'rangpur',
            'mymensingh' => 'mymensingh',
            'gazipur' => 'gazipur',
            'narayanganj' => 'narayanganj',
            'cumilla' => 'cumilla',
            'comilla' => 'cumilla',
            'savar' => 'savar',
            'bogura' => 'bogura',
            'bogra' => 'bogura',
            'jashore' => 'jashore',
            'jessore' => 'jashore',
            "cox's bazar" => 'coxsbazar',
            'coxs bazar' => 'coxsbazar',
        ];

        foreach ($cityAliases as $needle => $canonical) {
            if (str_contains($lower, $needle)) {
                return $canonical;
            }
        }

        return null;
    }

    private function normalizeCityName(string $city): ?string
    {
        $clean = strtolower(trim($city));
        if ($clean === '') {
            return null;
        }

        return $this->extractNormalizedCity($clean) ?? $clean;
    }

    /**
     * @return list<string>
     */
    private function extractIssueKeywords(string $text): array
    {
        $lower = strtolower($text);
        $terms = ['screen', 'display', 'battery', 'charging', 'port', 'motherboard', 'logic board', 'keyboard', 'hinge', 'speaker', 'camera', 'water', 'software', 'bios', 'ssd', 'ram', 'thermal', 'fan', 'gpu', 'micro-soldering'];
        $hits = [];
        foreach ($terms as $term) {
            if (str_contains($lower, $term)) {
                $hits[] = $term;
            }
        }
        return $hits;
    }

    private function recordLogRow(
        string $channel,
        string $recipient,
        string $subject,
        string $body,
        string $provider,
        ?string $providerRef,
        string $status,
        ?int $repairRequestId = null,
        ?int $deliveryJobId = null
    ): void {
        try {
            if (!Schema::hasTable('notification_logs')) {
                return;
            }

            $safeStatus = in_array($status, ['QUEUED', 'SENT', 'FAILED'], true) ? $status : 'SENT';

            DB::table('notification_logs')->insert([
                'repair_request_id' => $repairRequestId,
                'delivery_job_id' => $deliveryJobId,
                'channel' => $channel,
                'recipient' => mb_substr($recipient, 0, 190),
                'subject' => mb_substr($subject, 0, 190),
                'body' => mb_substr($body, 0, 800),
                'provider' => $provider,
                'provider_ref' => $providerRef,
                'status' => $safeStatus,
                'sent_at' => $safeStatus === 'SENT' ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[MultiChannelNotificationService] Could not insert notification_logs row: ' . $e->getMessage());
        }
    }
}
