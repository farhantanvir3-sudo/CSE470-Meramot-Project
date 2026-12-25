<?php

namespace App\Http\Controllers;

use App\Models\AiServiceSuggestion;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ShopService;
use App\Models\VendorProfile;
use App\Services\AISummaryService;
use App\Services\GadgetSpecLookupService;
use App\Services\GeminiHydrogenService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * Gemini 4 Helium AI Feature Endpoints (CSE 471 -> CSE 470 Integration)
 * ============================================================================
 * Handles:
 *   1. Live Device Model Match & Distinguishing Spec Auto-Fill (`POST /api/ai/suggest-model`)
 *   2. Banglish/Bengali/English Auto Issue Classification (`POST /api/ai/classify-issue`)
 *   3. Cached DB-Backed AI Problem Summary (`POST /ai/summarize-issue`)
 *   4. Vendor AI Service Suggestions CRUD (`PATCH/POST /vendor/ai-suggestions/...`)
 * ============================================================================
 */
class AiFeatureController extends Controller
{
    public function __construct(
        private readonly GeminiHydrogenService $gemini,
        private readonly AISummaryService $summaryService
    ) {
    }

    /**
     * Live Mistri AI Online / Offline Status & Countdown (`GET /api/ai/status`).
     */
    public function status()
    {
        return response()->json($this->gemini->getAiStatus());
    }

    /**
     * Live Device Model Match (`POST /api/ai/suggest-model`).
     */
    public function suggestModel(Request $request)
    {
        $validated = $request->validate([
            'brand' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:150',
            'deeperSearch' => 'nullable|boolean',
            'deviceType' => 'nullable|string|max:80',
        ]);

        $brand = trim((string) ($validated['brand'] ?? ''));
        $model = trim((string) ($validated['model'] ?? ''));
        $deeper = (bool) ($validated['deeperSearch'] ?? false);
        $deviceType = trim((string) ($validated['deviceType'] ?? ''));

        if ($brand === '' && $model === '') {
            return response()->json(['ok' => false, 'suggestions' => [], 'isAppliance' => false, 'isRubbish' => false]);
        }

        $result = $this->gemini->suggestDeviceModel($brand, $model, $deeper, $deviceType !== '' ? $deviceType : null);

        return response()->json($result);
    }

    /**
     * Resolve formatted uppercase brand/model, release year, and specs (`POST /api/ai/resolve-device-specs`).
     */
    public function resolveDeviceSpecs(Request $request, GadgetSpecLookupService $specLookup)
    {
        $validated = $request->validate([
            'brand' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:150',
            'deviceType' => 'nullable|string|max:80',
        ]);

        $brand = trim((string) ($validated['brand'] ?? ''));
        $model = trim((string) ($validated['model'] ?? ''));
        $deviceType = trim((string) ($validated['deviceType'] ?? ''));

        if ($brand === '' && $model === '') {
            return response()->json([
                'ok' => false,
                'brand' => '',
                'model_name' => '',
                'device_type' => $deviceType,
                'year' => '',
                'specs' => '',
                'sources' => [],
            ]);
        }

        return response()->json($specLookup->resolveForForm(
            $brand,
            $model,
            $deviceType !== '' ? $deviceType : null
        ));
    }

    /**
     * Auto-classify Issue Category from Banglish / Bengali / English (`POST /api/ai/classify-issue`).
     */
    public function classifyIssue(Request $request)
    {
        $validated = $request->validate([
            'problem' => 'required|string|max:3000',
        ]);

        $result = $this->gemini->classifyIssueCategory((string) $validated['problem']);

        return response()->json($result);
    }

    /**
     * Generate or return cached AI Problem Summary for a RepairRequest (`POST /ai/summarize-issue`).
     */
    public function summarizeIssue(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $validated = $request->validate([
            'request_id' => 'required|integer|exists:repair_requests,id',
            'force' => 'nullable|boolean',
        ]);

        $repairRequest = RepairRequest::findOrFail((int) $validated['request_id']);

        $isOwnerCustomer = (int) $repairRequest->customer_id === (int) $user->id;
        $isAdmin = $user->role === 'admin';
        $isApprovedVendor = false;

        if ($user->role === 'vendor') {
            $vp = VendorProfile::where('user_id', $user->id)->first();
            $isApprovedVendor = $vp && $vp->verification_status === 'approved';
        }

        if (!$isOwnerCustomer && !$isAdmin && !$isApprovedVendor) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized to view or summarize this request.'], 403);
        }

        $force = (bool) ($validated['force'] ?? false) && ($isApprovedVendor || $isAdmin);
        $result = $this->summaryService->summarize(
            $repairRequest,
            (int) $user->id,
            true,
            !$force
        );

        return response()->json([
            'ok' => true,
            'cached' => (bool) ($result['cached'] ?? false),
            'provider' => $result['provider'] ?? 'meramot-triage-engine',
            'model_name' => $result['model_name'] ?? 'gemini-4-helium',
            'summary' => $result['summary'] ?? '',
            'suspected_faults' => $result['suspected_faults'] ?? [],
            'suggested_parts' => $result['suggested_parts'] ?? [],
            'risk_level' => $result['risk_level'] ?? 'MEDIUM',
            'estimated_bench_time_hours' => $result['estimated_bench_time_hours'] ?? 2.0,
            'estimated_cost_min' => $result['estimated_cost_min'] ?? null,
            'estimated_cost_max' => $result['estimated_cost_max'] ?? null,
            'quota_exceeded' => (bool) ($result['quota_exceeded'] ?? false),
            'quota_message' => $result['quota_message'] ?? null,
            'reset_at' => $result['reset_at'] ?? $this->gemini->quotaResetAt(),
            'retry_after_seconds' => $result['retry_after_seconds'] ?? $this->gemini->quotaRetryAfterSeconds(),
            'eta_text' => $result['eta_text'] ?? $this->gemini->quotaEtaText(),
        ]);
    }

    /**
     * Toggle Vendor AI Service Suggestions preference (`PATCH /vendor/ai-suggestions/preferences`).
     */
    public function updateVendorAiPreferences(Request $request)
    {
        $shop = $this->resolveAuthorizedVendorShop($request);
        $validated = $request->validate([
            'ai_suggestions_enabled' => 'required|boolean',
        ]);

        $enabled = (bool) $validated['ai_suggestions_enabled'];
        $shop->update(['ai_suggestions_enabled' => $enabled]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'ai_suggestions_enabled' => $enabled,
                'message' => 'AI suggestion preferences updated.',
            ]);
        }

        return back()->with('success', 'AI Service Suggestions ' . ($enabled ? 'enabled' : 'disabled') . " for {$shop->name}.");
    }

    /**
     * Generate AI Service Suggestions for the vendor's workshop (`POST /vendor/ai-suggestions/generate`).
     */
    public function generateVendorServiceSuggestions(Request $request)
    {
        $shop = $this->resolveAuthorizedVendorShop($request);

        if (!$shop->ai_suggestions_enabled) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => 'AI suggestions are disabled for this workshop.'], 422);
            }
            return back()->with('warning', 'Enable AI Service Suggestions first to generate recommendations.');
        }

        $existingServiceNames = ShopService::where('shop_id', $shop->id)->pluck('name')->all();
        $aiResponse = $this->gemini->suggestVendorServices(
            is_array($shop->specialties) ? $shop->specialties : [],
            $existingServiceNames
        );

        $quotaExceeded = !empty($aiResponse['quota_exceeded']);
        $quotaMessage = $quotaExceeded
            ? ($aiResponse['quota_message'] ?? $this->gemini->quotaExceededMessage())
            : null;

        $rawSuggestions = (array) ($aiResponse['suggestions'] ?? []);
        if (empty($aiResponse['ok']) || empty($rawSuggestions)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'suggestions' => [],
                    'message' => $quotaMessage ?: 'No new suggestions right now.',
                    'quota_exceeded' => $quotaExceeded,
                    'quota_message' => $quotaMessage,
                    'reset_at' => $quotaExceeded ? ($aiResponse['reset_at'] ?? $this->gemini->quotaResetAt()) : null,
                    'retry_after_seconds' => $quotaExceeded ? ($aiResponse['retry_after_seconds'] ?? $this->gemini->quotaRetryAfterSeconds()) : null,
                    'eta_text' => $quotaExceeded ? ($aiResponse['eta_text'] ?? $this->gemini->quotaEtaText()) : null,
                ], $quotaExceeded ? 429 : 200);
            }
            $redirect = back()->with('info', $quotaMessage ?: 'No new service suggestions available for your current catalog.');
            if ($quotaExceeded) {
                $redirect->with('ai_quota_exceeded', $quotaMessage);
            }
            return $redirect;
        }

        $existingLower = array_map(fn ($s) => mb_strtolower(trim((string) $s)), $existingServiceNames);
        $priorSuggestionsLower = AiServiceSuggestion::where('repair_shop_id', $shop->id)
            ->pluck('suggested_name')
            ->map(fn ($s) => mb_strtolower(trim((string) $s)))
            ->all();

        $created = [];
        foreach ($rawSuggestions as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['suggestedName'] ?? ''));
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            if (in_array($key, $existingLower, true) || in_array($key, $priorSuggestionsLower, true)) {
                continue;
            }

            $priceVal = isset($item['suggestedPrice']) && is_numeric($item['suggestedPrice'])
                ? max(100, round((float) $item['suggestedPrice'], 2))
                : null;

            $row = AiServiceSuggestion::create([
                'repair_shop_id' => $shop->id,
                'suggested_name' => Str::limit($name, 155, ''),
                'device_type' => Str::limit(trim((string) ($item['deviceType'] ?? 'Laptop')), 75, ''),
                'issue_category' => Str::limit(trim((string) ($item['issueCategory'] ?? 'Hardware Diagnostics')), 95, ''),
                'suggested_desc' => trim((string) ($item['suggestedDesc'] ?? '')),
                'suggested_price' => $priceVal,
                'status' => 'PENDING',
            ]);
            $created[] = $row;
            $priorSuggestionsLower[] = $key;
        }

        $msg = count($created) > 0
            ? 'Generated ' . count($created) . ' Mistri AI service recommendation(s).'
            : 'Your catalog already covers all current Mistri AI recommendations.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $msg,
                'suggestions' => $created,
                'quota_exceeded' => $quotaExceeded,
                'quota_message' => $quotaMessage,
                'reset_at' => $quotaExceeded ? ($aiResponse['reset_at'] ?? $this->gemini->quotaResetAt()) : null,
                'retry_after_seconds' => $quotaExceeded ? ($aiResponse['retry_after_seconds'] ?? $this->gemini->quotaRetryAfterSeconds()) : null,
                'eta_text' => $quotaExceeded ? ($aiResponse['eta_text'] ?? $this->gemini->quotaEtaText()) : null,
            ]);
        }

        $redirect = back()->with('success', $msg);
        if ($quotaExceeded) {
            $redirect->with('ai_quota_exceeded', $quotaMessage);
        }

        return $redirect;
    }

    /**
     * Accept an AI suggestion and publish it into `shop_services` (`POST /vendor/ai-suggestions/{suggestion}/accept`).
     */
    public function acceptVendorServiceSuggestion(Request $request, AiServiceSuggestion $suggestion)
    {
        $shop = $this->resolveAuthorizedVendorShop($request, (int) $suggestion->repair_shop_id);

        $validated = $request->validate([
            'price' => 'nullable|numeric|min:50|max:500000',
            'name' => 'nullable|string|max:160',
        ]);

        $serviceName = trim((string) ($validated['name'] ?? $suggestion->suggested_name)) ?: $suggestion->suggested_name;
        $price = isset($validated['price'])
            ? round((float) $validated['price'], 2)
            : round((float) ($suggestion->suggested_price ?? 1500), 2);

        $baseSlug = Str::slug($serviceName) ?: ('service-' . $suggestion->id);
        $slug = $baseSlug . '-' . $shop->id;

        $service = ShopService::updateOrCreate(
            ['shop_id' => $shop->id, 'slug' => $slug],
            [
                'name' => $serviceName,
                'short_description' => Str::limit((string) ($suggestion->suggested_desc ?: "Professional {$serviceName}"), 140),
                'description' => (string) ($suggestion->suggested_desc ?: "Verified workshop service for {$serviceName}."),
                'device_type' => $suggestion->device_type ?: 'Electronic Device',
                'issue_category' => $suggestion->issue_category ?: 'Hardware Diagnostics',
                'pricing_type' => 'FIXED',
                'base_price' => $price,
                'regular_price' => $price,
                'estimated_days_min' => 1,
                'estimated_days_max' => 2,
                'includes_pickup' => $shop->supportsCourierPickup(),
                'includes_delivery' => $shop->supportsCourierPickup(),
                'is_active' => true,
            ]
        );

        $suggestion->update(['status' => 'ACCEPTED']);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => "Published '{$service->name}' to {$shop->name}.",
                'service_id' => $service->id,
            ]);
        }

        return back()->with('success', "Published '{$service->name}' (৳" . number_format($price) . ") to {$shop->name}.");
    }

    /**
     * Dismiss an AI service suggestion (`POST /vendor/ai-suggestions/{suggestion}/reject`).
     */
    public function rejectVendorServiceSuggestion(Request $request, AiServiceSuggestion $suggestion)
    {
        $this->resolveAuthorizedVendorShop($request, (int) $suggestion->repair_shop_id);
        $suggestion->update(['status' => 'REJECTED']);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Suggestion dismissed.']);
        }

        return back()->with('success', 'AI suggestion dismissed.');
    }

    private function resolveAuthorizedVendorShop(Request $request, ?int $explicitShopId = null): RepairShop
    {
        $user = $request->user();
        if (!$user || $user->role !== 'vendor') {
            abort(403, 'Only approved vendor accounts can manage AI service suggestions.');
        }

        $vendorProfile = VendorProfile::where('user_id', $user->id)->first();
        if (!$vendorProfile || $vendorProfile->verification_status !== 'approved') {
            abort(403, 'Approved vendor profile required.');
        }

        $shopId = $explicitShopId ?: ($request->input('shop_id') ? (int) $request->input('shop_id') : null);
        $query = RepairShop::where('vendor_profile_id', $vendorProfile->id);
        if ($shopId) {
            $query->where('id', $shopId);
        } else {
            $query->orderBy('id');
        }

        $shop = $query->first();
        if (!$shop) {
            abort(403, 'You do not own this workshop branch.');
        }

        return $shop;
    }
}
