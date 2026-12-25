<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\User;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Services\BangladeshLocationResolver;
use App\Services\GmailApiService;
use App\Services\MediaUploadService;
use App\Services\ServiceSuggestionCatalog;
use App\Services\VendorOnboardingService;
use App\Support\InputSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * FEATURE R11: Vendor Sign-Up, Onboarding, OTP Verification & Shop Setup Engine
 * ============================================================================
 * Assigned Developer: Farhan Tanvir [Student ID: 22299179] (Team Lead) | Sprint 1
 * MVC Layer: Controller
 * Supports:
 *   - Dedicated Vendor Sign-Up Application (`/vendor/apply` -> `/vendor/apply/success`)
 *     with live email availability check (`/api/vendors/check-email`), logo upload,
 *     mandatory map pin, Dual Shop Addresses, and Multi-Branch opt-in.
 *   - Vendor Onboarding Hub (`/vendor/onboarding`) & Status Tracker (`/vendor/status`)
 *     with Email + Phone OTP verification gating.
 *   - Post-Approval Shop Setup (`/vendor/setup-shop`) for vendor-defined pricing,
 *     service options, and available repair services before going public.
 *   - Admin Vendor Verification Desk (`adminIndex`, `approve`, `reject`, `toggleFeatured`).
 * ============================================================================
 */
class VendorOnboardingController extends Controller
{
    public function __construct(
        private readonly VendorOnboardingService $onboarding
    ) {
    }

    /**
     * Live Email Availability Check (`GET /api/vendors/check-email?email=...`)
     */
    public function checkEmail(Request $request)
    {
        $email = strtolower(trim((string) $request->query('email', '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['available' => false, 'message' => 'Please enter a valid email address.'], 400);
        }

        $currentUserId = $request->user()?->id;

        $userExists = User::where('email', $email)
            ->when($currentUserId, fn ($q) => $q->where('id', '!=', $currentUserId))
            ->exists();

        if ($userExists) {
            return response()->json([
                'available' => false,
                'message' => 'An account with this email already exists.',
            ]);
        }

        $appExists = VendorProfile::where('business_email', $email)
            ->when($currentUserId, fn ($q) => $q->where('user_id', '!=', $currentUserId))
            ->exists();

        if ($appExists) {
            return response()->json([
                'available' => false,
                'message' => 'A vendor application with this business email already exists.',
            ]);
        }

        return response()->json(['available' => true]);
    }

    /**
     * Dedicated Vendor Application Form (`GET /vendor/apply`)
     */
    public function showApply(Request $request)
    {
        $user = $request->user();
        $profile = null;
        $isEditMode = false;

        if ($user) {
            if (in_array($user->role, ['delivery_agent', 'delivery'], true)) {
                return redirect('/delivery');
            }
            if ($user->role === 'admin') {
                return redirect('/admin/vendors/pending');
            }
        }

        if ($user && $user->role === 'vendor') {
            $profile = VendorProfile::with(['shops', 'shops.servicePackages:id'])->where('user_id', $user->id)->first();
            if ($profile) {
                if ($profile->verification_status === 'approved') {
                    $primaryShop = $profile->shops->sortBy('id')->first();
                    $needsInitialSetup = $primaryShop && !$primaryShop->setup_complete && $primaryShop->inspection_fee === null;
                    return redirect($needsInitialSetup ? '/vendor/setup-shop' : '/vendor/dashboard');
                }
                $isEditMode = in_array($profile->verification_status, ['pending', 'under_review', 'rejected'], true);
            }
        }

        $availablePackages = $this->onboarding->activePlatformPackages();

        return view('vendor.apply', compact('profile', 'isEditMode', 'availablePackages'));
    }

    /**
     * Submit or Update Dedicated Vendor Application (`POST /vendor/apply`)
     */
    public function storeApply(Request $request)
    {
        $authUser = $request->user();
        $existingProfile = ($authUser && $authUser->role === 'vendor')
            ? VendorProfile::with('shops')->where('user_id', $authUser->id)->first()
            : null;
        $isEditMode = $existingProfile && in_array($existingProfile->verification_status, ['pending', 'under_review', 'rejected'], true);

        $rules = [
            'owner_name' => 'required|string|max:150',
            'business_email' => 'required|email|max:180',
            'phone' => 'required|string|max:30',
            'shop_name' => 'required|string|max:255',
            'business_license_no' => 'nullable|string|max:100',
            'nid_number' => 'nullable|string|max:30',
            'shop_latitude' => 'required|numeric|between:20.5,26.7',
            'shop_longitude' => 'required|numeric|between:88.0,92.7',
            'gps_address' => 'nullable|string|max:500',
            'same_as_gps_location' => 'nullable|boolean',
            'shop_address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'is_branched' => 'nullable|boolean',
            'branch_name' => 'nullable|string|max:120',
            'specialties' => 'nullable',
            'courier_pickup' => 'nullable|boolean',
            'in_shop_repair' => 'nullable|boolean',
            'spare_parts' => 'nullable|boolean',
            'provides_fixed_packages' => 'nullable|boolean',
            'service_package_ids' => 'nullable|array|max:100',
            'service_package_ids.*' => 'integer',
            'notes' => 'nullable|string|max:2000',
            'logo' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif|max:15360',
            'logo_url' => 'nullable|string',
            'verification_document' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif,application/pdf|max:15360',
            'accept_warranty_agreement' => 'accepted',
        ];
        if (!$isEditMode) {
            $rules['password'] = 'required|string|min:8|confirmed';
        }

        $validated = $request->validate($rules, [
            'shop_latitude.required' => 'Please pick your shop location on the OpenStreetMap picker.',
            'shop_longitude.required' => 'Please pick your shop location on the OpenStreetMap picker.',
            'accept_warranty_agreement.accepted' => 'You must accept the Meramot 7-Day Customer Protection & Warranty Agreement to apply as a partner vendor.',
        ]);

        $cleanPhone = InputSanitizer::sanitizePhone($validated['phone']);
        if (!InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages(['phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).']);
        }
        $cleanNid = InputSanitizer::sanitizeDigits($validated['nid_number'] ?? null);
        if ($cleanNid !== null && !InputSanitizer::isValidNid($cleanNid)) {
            throw ValidationException::withMessages(['nid_number' => 'National ID must be 10, 13, or 17 digits (numbers only).']);
        }

        $email = strtolower(trim($validated['business_email']));
        $emailTaken = User::where('email', $email)->when($isEditMode && $authUser, fn ($q) => $q->where('id', '!=', $authUser->id))->exists()
            || VendorProfile::where('business_email', $email)->when($isEditMode && $existingProfile, fn ($q) => $q->where('id', '!=', $existingProfile->id))->exists();
        if ($emailTaken) {
            throw ValidationException::withMessages(['business_email' => 'An account or vendor application with this email already exists. Please sign in instead.']);
        }

        $geo = $this->onboarding->resolveGeoAndDualAddresses($validated, $request->boolean('same_as_gps_location'));
        $pkgOpt = $this->onboarding->normalizePackageOptIn($request);
        $caps = $this->onboarding->normalizeCapabilitiesAndSpecialties($request, $validated, $pkgOpt, $existingProfile, false);
        $media = $this->onboarding->resolveApplicationMedia($request, $validated, $existingProfile);

        $profile = $this->onboarding->persistVendorApplication(
            $request, $authUser, $existingProfile, $isEditMode, $validated, $email, $cleanPhone, $cleanNid, $geo, $caps, $pkgOpt, $media
        );

        app(\App\Services\NotificationHubService::class)->notifyAdmins(
            sourceKey: 'vendor_applications',
            type: 'VENDOR_APPLICATION',
            title: $isEditMode ? "Vendor Application Updated: {$profile->shop_name}" : "New Vendor Application: {$profile->shop_name}",
            message: "{$profile->owner_name} ({$profile->area}, {$profile->city}) submitted workshop verification.",
            actionUrl: '/admin/vendors/pending'
        );

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => $isEditMode ? 'Vendor application updated and resubmitted for review' : 'Vendor application submitted successfully',
                'application' => $profile->fresh('shops'),
            ], $isEditMode ? 200 : 201);
        }

        return $isEditMode
            ? redirect()->route('vendor.status')->with('success', 'Your vendor application has been updated and resubmitted for admin review.')
            : redirect()->route('vendor.apply.success', ['id' => $profile->id]);
    }

    /**
     * Application Submitted Confirmation Screen (`GET /vendor/apply/success`)
     */
    public function showApplySuccess(Request $request)
    {
        $applicationId = $request->query('id');
        return view('vendor.apply-success', compact('applicationId'));
    }

    /**
     * Vendor Application Status Page (`GET /vendor/status`)
     */
    public function showStatus(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }
        if (in_array($user->role, ['delivery_agent', 'delivery'], true)) {
            return redirect('/delivery');
        }
        if ($user->role === 'admin') {
            return redirect('/admin/vendors/pending');
        }

        $profile = VendorProfile::with('shops')->where('user_id', $user->id)->first();
        if (!$profile) {
            return redirect()->route('vendor.apply');
        }

        $primaryShop = $profile->shops->sortBy('id')->first();

        return view('vendor.status', compact('profile', 'primaryShop', 'user'));
    }

    /**
     * Post-Approval Shop Setup Screen (`GET /vendor/setup-shop`)
     */
    public function showSetupShop(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }
        if (in_array($user->role, ['delivery_agent', 'delivery'], true)) {
            return redirect('/delivery');
        }
        if ($user->role === 'admin') {
            return redirect('/admin/vendors/pending');
        }
        if ($user->role !== 'vendor') {
            return redirect()->route('vendor.apply');
        }

        $profile = VendorProfile::with('shops')->where('user_id', $user->id)->first();
        if (!$profile) {
            return redirect()->route('vendor.apply');
        }
        if ($profile->verification_status !== 'approved') {
            return redirect()->route('vendor.onboarding')
                ->withErrors(['setup' => 'Your vendor application must be approved by an admin before completing shop setup.']);
        }

        $branches = $profile->shops->sortBy('id')->values();
        $requestedShopId = $request->query('shop_id');
        if ($requestedShopId !== null && ctype_digit((string) $requestedShopId)) {
            $primaryShop = $branches->firstWhere('id', (int) $requestedShopId) ?? $branches->first();
        } else {
            $primaryShop = $branches->first();
        }

        if ($primaryShop) {
            $primaryShop->load([
                'services' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'),
                'servicePackages:id',
            ]);
        }

        $onboardingTags = self::onboardingSpecialtyTags($profile);
        $serviceSuggestions = ServiceSuggestionCatalog::forTags($onboardingTags);
        $availablePackages = $this->onboarding->activePlatformPackages();

        return view('vendor.setup-shop', compact('profile', 'primaryShop', 'branches', 'user', 'onboardingTags', 'serviceSuggestions', 'availablePackages'));
    }

    /**
     * Specialty tags the vendor selected during onboarding (independent of the
     * fixed-price services they later publish).
     *
     * @return array<int, string>
     */
    private static function onboardingSpecialtyTags(VendorProfile $profile): array
    {
        $raw = $profile->categories;
        if (empty($raw) || !is_array($raw)) {
            $raw = $profile->specialties;
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : explode(',', $raw);
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($t) => trim((string) $t), (array) $raw),
            // Skip service-mode flags such as COURIER_PICKUP / IN_SHOP_REPAIR
            fn ($t) => $t !== '' && !preg_match('/^[A-Z_]+$/', $t)
        )));
    }

    /**
     * Save Post-Approval Shop Setup (`POST /vendor/setup-shop`)
     */
    public function completeSetupShop(Request $request)
    {
        $user = $request->user();
        if (!$user || $user->role !== 'vendor') {
            return redirect()->route('login');
        }

        $profile = VendorProfile::with('shops')->where('user_id', $user->id)->firstOrFail();
        if ($profile->verification_status !== 'approved') {
            return redirect()->route('vendor.onboarding')
                ->withErrors(['setup' => 'Only approved vendors can complete shop setup.']);
        }

        $validated = $request->validate([
            'shop_id' => 'nullable|integer',
            'sync_pricing_all_branches' => 'nullable|boolean',
            'shop_name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'description' => 'nullable|string|max:2000',
            'address' => 'required|string|max:500',
            'gps_address' => 'nullable|string|max:500',
            'same_as_gps_location' => 'nullable|boolean',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'latitude' => 'nullable|numeric|between:20.5,26.7',
            'longitude' => 'nullable|numeric|between:88.0,92.7',
            'courier_pickup' => 'nullable|boolean',
            'in_shop_repair' => 'nullable|boolean',
            'spare_parts' => 'nullable|boolean',
            'inspection_fee' => 'nullable|numeric|min:0',
            'base_labor_fee' => 'nullable|numeric|min:0',
            'pickup_fee' => 'nullable|numeric|min:0',
            'express_fee' => 'nullable|numeric|min:0',
            // Fixed-price services & packages are optional: new vendors start with an empty list.
            'provides_fixed_packages' => 'nullable|boolean',
            'service_package_ids' => 'nullable|array|max:100',
            'service_package_ids.*' => 'integer',
            'skill_tags' => 'nullable|array|max:50',
            'skill_tags.*' => 'nullable|string|max:600',
            'logo' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif|max:15360',
            'banner' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif|max:15360',
        ], [
            'skill_tags.max' => 'You can publish up to 50 fixed-price services and packages.',
        ]);

        $cleanPhone = InputSanitizer::sanitizePhone($validated['phone']);
        if (!InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages(['phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).']);
        }

        $pkgOpt = $this->onboarding->normalizePackageOptIn($request);
        $caps = $this->onboarding->normalizeCapabilitiesAndSpecialties($request, $validated, $pkgOpt, $profile, false);
        $offersRepairs = $caps['offers_repairs'];

        if ($offersRepairs && (!isset($validated['inspection_fee']) || $validated['inspection_fee'] === '' || !isset($validated['base_labor_fee']) || $validated['base_labor_fee'] === '')) {
            throw ValidationException::withMessages(['inspection_fee' => 'Please enter inspection and base labor fees for repair services (enter 0 if complimentary).']);
        }

        $inspectionFee = $offersRepairs ? (float) $validated['inspection_fee'] : (float) ($validated['inspection_fee'] ?? 0);
        $baseLaborFee = $offersRepairs ? (float) $validated['base_labor_fee'] : (float) ($validated['base_labor_fee'] ?? 0);

        $firstShop = $profile->shops->sortBy('id')->first();
        $requestedShopId = !empty($validated['shop_id']) ? (int) $validated['shop_id'] : null;
        $primaryShop = $requestedShopId ? ($profile->shops->firstWhere('id', $requestedShopId) ?? $firstShop) : $firstShop;
        $isEditingFirstShop = !$primaryShop || !$firstShop || (int) $primaryShop->id === (int) $firstShop->id;

        $geo = $this->onboarding->resolveGeoAndDualAddresses(
            $validated,
            $request->boolean('same_as_gps_location'),
            (float) ($primaryShop?->latitude ?? $profile->shop_latitude ?? 23.7937),
            (float) ($primaryShop?->longitude ?? $profile->shop_longitude ?? 90.4066),
            false,
            'address',
            $primaryShop?->gps_address ?: trim($validated['address'])
        );

        $logoUrl = MediaUploadService::fromRequest($request, 'logo', $primaryShop?->logo_url ?: $profile->logo_url, 1000, 84);
        $bannerUrl = MediaUploadService::fromRequest($request, 'banner', $primaryShop?->banner_url, 1400, 82);

        $skillTags = array_values(array_filter(array_map(fn ($t) => trim((string) $t), $validated['skill_tags'] ?? [])));
        $parsedServices = $this->onboarding->parseSkillTagServices($skillTags);
        $shopSpecialties = $this->onboarding->mergeShopSpecialties(self::onboardingSpecialtyTags($profile), $parsedServices);

        $shop = $this->onboarding->persistShopSetup(
            $request, $user, $profile, $primaryShop, $isEditingFirstShop, $validated, $cleanPhone,
            $geo, $caps, $pkgOpt, $inspectionFee, $baseLaborFee, $logoUrl, $bannerUrl, $parsedServices, $shopSpecialties
        );

        if (!$isEditingFirstShop && $shop) {
            return redirect('/vendor/dashboard?shop_id=' . $shop->id)
                ->with('success', "Branch pricing and setup updated for '{$shop->name}" . ($shop->display_branch_tag ? " [{$shop->display_branch_tag}]" : '') . "'.");
        }

        return redirect()
            ->route('vendor.dashboard')
            ->with('success', "Shop setup completed. '{$validated['shop_name']}' is now verified and active on the Meramot marketplace.");
    }

    /**
     * Display vendor onboarding status or application view (`GET /vendor/onboarding`).
     * Guest-safe: never exposes User #1's profile when unauthenticated.
     */
    public function show(Request $request)
    {
        $user = $request->user();
        if (
            $user
            && in_array($user->role, ['delivery_agent', 'delivery'], true)
            && !$request->expectsJson()
            && !$request->is('api/*')
        ) {
            return redirect('/delivery');
        }

        $profile = $user
            ? VendorProfile::with(['shops', 'shops.servicePackages:id'])->where('user_id', $user->id)->first()
            : null;

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'data' => $profile,
            ]);
        }

        $availablePackages = $this->onboarding->activePlatformPackages();

        return view('vendor.onboarding', compact('profile', 'availablePackages'));
    }

    /**
     * Store new or updated vendor profile application with coherent Dual Addresses & optional Branching (`POST /vendor/onboarding`).
     */
    public function store(Request $request)
    {
        $isJsonRequest = $request->expectsJson() || $request->is('api/*');
        $authUser = $request->user();

        if ($authUser) {
            if (in_array(strtolower(trim((string) $authUser->role)), ['admin', 'delivery', 'delivery_agent'], true)) {
                if ($isJsonRequest) {
                    return response()->json(['status' => 'error', 'message' => 'Administrators and delivery agents cannot submit vendor onboarding applications.'], 403);
                }
                abort(403, 'Administrators and delivery agents cannot submit vendor onboarding applications.');
            }

            if (VendorProfile::where('user_id', $authUser->id)->where('verification_status', 'approved')->exists()) {
                if ($isJsonRequest) {
                    return response()->json(['status' => 'error', 'message' => 'Your vendor profile is already approved and cannot be reset via onboarding.'], 403);
                }
                abort(403, 'Your vendor profile is already approved and cannot be reset via onboarding.');
            }
        }

        $validated = $request->validate([
            'owner_name' => 'nullable|string|max:150',
            'owner_email' => 'nullable|email|max:180',
            'owner_phone' => 'nullable|string|max:30',
            'owner_password' => 'nullable|string|min:8|max:100',
            'shop_name' => 'required|string|max:255',
            'business_license_no' => 'required|string|max:100',
            'nid_number' => 'required|string|max:30',
            'gps_address' => 'nullable|string|max:500',
            'same_as_gps_location' => 'nullable|boolean',
            'shop_address' => 'nullable|string|max:500',
            'shop_latitude' => 'nullable|numeric|between:20.5,26.7',
            'shop_longitude' => 'nullable|numeric|between:88.0,92.7',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'is_branched' => 'nullable|boolean',
            'branch_name' => 'nullable|string|max:120',
            'categories' => 'required|array|min:1',
            'courier_pickup' => 'nullable|boolean',
            'in_shop_repair' => 'nullable|boolean',
            'spare_parts' => 'nullable|boolean',
            'provides_fixed_packages' => 'nullable|boolean',
            'service_package_ids' => 'nullable|array|max:100',
            'service_package_ids.*' => 'integer',
            'logo' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif|max:15360',
            'verification_document' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif,application/pdf|max:15360',
            'accept_warranty_agreement' => 'accepted',
        ], [
            'accept_warranty_agreement.accepted' => 'You must accept the Meramot 7-Day Customer Protection & Warranty Agreement to apply as a partner vendor.',
        ]);

        $cleanOwnerPhone = InputSanitizer::sanitizePhone($validated['owner_phone'] ?? null);
        if ($cleanOwnerPhone !== null && !InputSanitizer::isValidBdPhone($cleanOwnerPhone)) {
            throw ValidationException::withMessages(['owner_phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).']);
        }
        $cleanNid = InputSanitizer::sanitizeDigits($validated['nid_number']);
        if (!InputSanitizer::isValidNid($cleanNid)) {
            throw ValidationException::withMessages(['nid_number' => 'National ID must be 10, 13, or 17 digits (numbers only).']);
        }

        $pkgOpt = $this->onboarding->normalizePackageOptIn($request);
        $caps = $this->onboarding->normalizeCapabilitiesAndSpecialties($request, $validated, $pkgOpt, null, true);
        $geo = $this->onboarding->resolveGeoAndDualAddresses($validated, $request->boolean('same_as_gps_location'), 23.7937, 90.4066, true);

        $profile = $this->onboarding->persistOnboardingSubmission($request, $validated, $cleanOwnerPhone, $cleanNid, $geo, $caps, $pkgOpt);

        app(\App\Services\NotificationHubService::class)->notifyAdmins(
            sourceKey: 'vendor_applications',
            type: 'VENDOR_APPLICATION',
            title: "New Vendor Application: {$profile->shop_name}",
            message: "{$profile->owner_name} ({$geo['city']}, {$geo['area']}) submitted workshop verification.",
            actionUrl: '/admin/vendors/pending'
        );

        if ($isJsonRequest) {
            return response()->json([
                'status' => 'success',
                'message' => 'Vendor application submitted successfully for administrative audit.',
                'data' => $profile->fresh('shops'),
            ], 201);
        }

        return redirect()
            ->route('vendor.onboarding')
            ->with('success', 'Vendor application submitted. Status is currently PENDING administrative trade verification.');
    }

    /**
     * Admin Web Desk: Review Pending, Under Review, Rejected & Approved Vendor Profiles (Feature R11).
     * Route: GET /admin/vendors/pending
     */
    public function adminIndex(Request $request)
    {
        $pendingVendors = VendorProfile::with(['user', 'shops', 'shops.servicePackages:id'])
            ->whereIn('verification_status', ['pending', 'under_review'])
            ->orderByDesc('updated_at')
            ->get();

        $rejectedVendors = VendorProfile::with(['user', 'shops', 'shops.servicePackages:id'])
            ->where('verification_status', 'rejected')
            ->orderByDesc('updated_at')
            ->take(20)
            ->get();

        $search = trim((string) $request->query('q', ''));
        $colBrand = trim((string) $request->query('col_brand', ''));
        $colCity = trim((string) $request->query('col_city', ''));
        $colLicense = trim((string) $request->query('col_license', ''));

        $shopStatuses = array_values(array_filter(array_map('strval', (array) $request->query('shop_status', []))));
        $selectedCities = array_values(array_filter(array_map(fn ($v) => strtolower(trim((string) $v)), (array) $request->query('cities', []))));
        $branchTiers = array_values(array_filter(array_map('strval', (array) $request->query('branch_tier', []))));
        $smsProFilter = array_values(array_filter(array_map('strval', (array) $request->query('sms_pro', []))));
        $featuredFilter = array_values(array_filter(array_map('strval', (array) $request->query('featured', []))));

        $sortCol = (string) $request->query('sort_col', '');
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $approvedQuery = VendorProfile::with(['user', 'shops', 'shops.servicePackages:id'])
            ->withCount('shops')
            ->where('verification_status', 'approved');

        if ($search !== '') {
            $needle = '%' . strtolower($search) . '%';
            $approvedQuery->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(COALESCE(shop_name, \'\')) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(brand_name, \'\')) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(city, \'\')) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(area, \'\')) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(business_license_no, \'\')) LIKE ?', [$needle]);
            });
        }

        if ($colBrand !== '') {
            $brandNeedle = '%' . strtolower($colBrand) . '%';
            $approvedQuery->where(function ($q) use ($brandNeedle) {
                $q->whereRaw('LOWER(COALESCE(shop_name, \'\')) LIKE ?', [$brandNeedle])
                    ->orWhereRaw('LOWER(COALESCE(brand_name, \'\')) LIKE ?', [$brandNeedle]);
            });
        }

        if ($shopStatuses !== []) {
            $approvedQuery->where(function ($group) use ($shopStatuses) {
                foreach ($shopStatuses as $st) {
                    if ($st === 'live') {
                        $group->orWhereHas('shops', fn ($sq) => $sq->where('is_public', true)->where('is_active', true));
                    } elseif ($st === 'setup_pending') {
                        $group->orWhereDoesntHave('shops', fn ($sq) => $sq->where('is_public', true)->where('is_active', true));
                    } elseif ($st === 'multi_branch') {
                        $group->orWhere('is_branched', true);
                    } elseif ($st === 'single_shop') {
                        $group->orWhere('is_branched', false);
                    }
                }
            });
        }

        if ($colCity !== '') {
            $cityNeedle = '%' . strtolower($colCity) . '%';
            $approvedQuery->where(function ($q) use ($cityNeedle) {
                $q->whereRaw('LOWER(COALESCE(city, \'\')) LIKE ?', [$cityNeedle])
                    ->orWhereRaw('LOWER(COALESCE(area, \'\')) LIKE ?', [$cityNeedle])
                    ->orWhereHas('shops', function ($sq) use ($cityNeedle) {
                        $sq->whereRaw('LOWER(COALESCE(city, \'\')) LIKE ?', [$cityNeedle])
                            ->orWhereRaw('LOWER(COALESCE(area, \'\')) LIKE ?', [$cityNeedle]);
                    });
            });
        }

        if ($selectedCities !== []) {
            $approvedQuery->where(function ($q) use ($selectedCities) {
                $q->whereIn(DB::raw('LOWER(COALESCE(city, \'\'))'), $selectedCities)
                    ->orWhereHas('shops', fn ($sq) => $sq->whereIn(DB::raw('LOWER(COALESCE(city, \'\'))'), $selectedCities));
            });
        }

        if ($branchTiers !== [] && count($branchTiers) < 2) {
            if (in_array('multi', $branchTiers, true)) {
                $approvedQuery->has('shops', '>=', 2);
            } elseif (in_array('single', $branchTiers, true)) {
                $approvedQuery->has('shops', '<=', 1);
            }
        }

        if ($colLicense !== '') {
            $licNeedle = '%' . strtolower($colLicense) . '%';
            $approvedQuery->whereRaw('LOWER(COALESCE(business_license_no, \'\')) LIKE ?', [$licNeedle]);
        }

        if ($smsProFilter !== [] && count($smsProFilter) < 2 && Schema::hasColumn('vendor_profiles', 'sms_lead_subscription_expires_at')) {
            if (in_array('pro', $smsProFilter, true)) {
                $approvedQuery->whereNotNull('sms_lead_subscription_expires_at')
                    ->where('sms_lead_subscription_expires_at', '>', now());
            } elseif (in_array('free', $smsProFilter, true)) {
                $approvedQuery->where(function ($q) {
                    $q->whereNull('sms_lead_subscription_expires_at')
                        ->orWhere('sms_lead_subscription_expires_at', '<=', now());
                });
            }
        }

        if ($featuredFilter !== [] && count($featuredFilter) < 2) {
            if (in_array('featured', $featuredFilter, true)) {
                $approvedQuery->whereHas('shops', fn ($sq) => $sq->where('is_featured', true));
            } elseif (in_array('standard', $featuredFilter, true)) {
                $approvedQuery->whereDoesntHave('shops', fn ($sq) => $sq->where('is_featured', true));
            }
        }

        if ($sortCol === 'brand') {
            $approvedQuery->orderByRaw('LOWER(COALESCE(brand_name, shop_name, \'\')) ' . $sortDir);
        } elseif ($sortCol === 'city') {
            $approvedQuery->orderByRaw('LOWER(COALESCE(city, \'\')) ' . $sortDir)
                ->orderByRaw('LOWER(COALESCE(area, \'\')) ' . $sortDir);
        } elseif ($sortCol === 'branches') {
            $approvedQuery->orderBy('shops_count', $sortDir);
        } elseif ($sortCol === 'license') {
            $approvedQuery->orderByRaw('LOWER(COALESCE(business_license_no, \'\')) ' . $sortDir);
        } else {
            $approvedQuery->orderByDesc('is_branched');
        }

        $approvedVendors = $approvedQuery
            ->orderBy('id')
            ->paginate(12)
            ->withQueryString();

        $distinctCities = VendorProfile::where('verification_status', 'approved')
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->pluck('city')
            ->merge(
                RepairShop::whereHas('vendorProfile', fn ($q) => $q->where('verification_status', 'approved'))
                    ->whereNotNull('city')
                    ->where('city', '!=', '')
                    ->pluck('city')
            )
            ->map(fn ($c) => trim((string) $c))
            ->filter()
            ->unique(fn ($c) => strtolower($c))
            ->sort()
            ->values()
            ->map(fn ($c) => ['value' => strtolower($c), 'label' => $c])
            ->all();

        $vendorFilterOptions = [
            'shop_status' => [
                ['value' => 'live', 'label' => 'Live'],
                ['value' => 'setup_pending', 'label' => 'Setup Pending'],
                ['value' => 'multi_branch', 'label' => 'Multi-Branch'],
                ['value' => 'single_shop', 'label' => 'Single Shop'],
            ],
            'cities' => $distinctCities,
            'branch_tier' => [
                ['value' => 'multi', 'label' => 'Multi-Branch (2+)'],
                ['value' => 'single', 'label' => 'Single Shop (1)'],
            ],
            'sms_pro' => [
                ['value' => 'pro', 'label' => 'Pro Active'],
                ['value' => 'free', 'label' => 'Free'],
            ],
            'featured' => [
                ['value' => 'featured', 'label' => 'Featured'],
                ['value' => 'standard', 'label' => 'Standard'],
            ],
        ];

        $activeVendorFilters = [
            'col_brand' => $colBrand,
            'shop_status' => $shopStatuses,
            'col_city' => $colCity,
            'cities' => $selectedCities,
            'branch_tier' => $branchTiers,
            'col_license' => $colLicense,
            'sms_pro' => $smsProFilter,
            'featured' => $featuredFilter,
        ];

        $pendingSmsSubscriptions = Schema::hasTable('vendor_subscription_requests')
            ? VendorSubscriptionRequest::with('vendorProfile.user')
                ->where('status', VendorSubscriptionRequest::STATUS_PENDING)
                ->orderByDesc('created_at')
                ->get()
            : collect();

        $recentSmsSubscriptions = Schema::hasTable('vendor_subscription_requests')
            ? VendorSubscriptionRequest::with(['vendorProfile.user', 'reviewedBy'])
                ->orderByDesc('id')
                ->limit(30)
                ->get()
            : collect();

        $activeSmsProCount = Schema::hasColumn('vendor_profiles', 'sms_lead_subscription_expires_at')
            ? VendorProfile::where('verification_status', 'approved')
                ->whereNotNull('sms_lead_subscription_expires_at')
                ->where('sms_lead_subscription_expires_at', '>', now())
                ->count()
            : 0;

        $stats = [
            'pendingCount' => VendorProfile::whereIn('verification_status', ['pending', 'under_review'])->count(),
            'underReviewCount' => VendorProfile::where('verification_status', 'under_review')->count(),
            'approvedCount' => VendorProfile::where('verification_status', 'approved')->count(),
            'rejectedCount' => VendorProfile::where('verification_status', 'rejected')->count(),
            'branchedBrandsCount' => VendorProfile::where('is_branched', true)->count(),
            'publicStorefrontsCount' => RepairShop::where('is_active', true)->where('is_public', true)->count(),
            'pendingSmsSubscriptionsCount' => $pendingSmsSubscriptions->count(),
            'activeSmsProCount' => $activeSmsProCount,
        ];

        $availablePackages = $this->onboarding->activePlatformPackages();

        return view('admin.verify-vendor', compact(
            'pendingVendors',
            'rejectedVendors',
            'approvedVendors',
            'stats',
            'search',
            'availablePackages',
            'pendingSmsSubscriptions',
            'recentSmsSubscriptions',
            'vendorFilterOptions',
            'activeVendorFilters'
        ));
    }

    /**
     * Admin Web Action: Approve vendor onboarding application.
     * Route: POST /admin/vendors/{id}/approve
     */
    public function approve($id)
    {
        $profile = VendorProfile::with(['user', 'shops'])->findOrFail($id);
        $previousStatus = $profile->verification_status;

        $profile->update([
            'verification_status' => 'approved',
            'rejection_reason' => null,
            'rejected_at' => null,
            'rejection_visible_until' => null,
            'reviewed_by_admin_id' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        if ($profile->user) {
            $profile->user->forceFill([
                'role' => 'vendor',
                'is_active' => true,
            ])->save();
        }

        $notifyEmail = $profile->business_email ?: $profile->user?->email;
        if (!empty($notifyEmail)) {
            app(GmailApiService::class)->sendVendorApprovalEmail(
                $notifyEmail,
                $profile->owner_name ?: ($profile->user?->name ?? 'Vendor Partner'),
                $profile->shop_name
            );
        }

        $requiresPostApprovalSetup = false;
        foreach ($profile->shops as $shop) {
            $alreadyConfigured = $shop->inspection_fee !== null
                && $shop->base_labor_fee !== null
                && !empty($shop->address);

            if ($alreadyConfigured) {
                $shop->update([
                    'is_active' => true,
                    'is_public' => true,
                    'setup_complete' => true,
                    'accepts_direct_orders' => true,
                ]);
            } else {
                $requiresPostApprovalSetup = true;
                $shop->update([
                    'is_active' => false,
                    'is_public' => false,
                    'setup_complete' => false,
                    'accepts_direct_orders' => false,
                ]);
            }

            if ($profile->provides_fixed_packages === true
                && is_array($profile->offered_package_ids)
                && !empty($profile->offered_package_ids)
                && Schema::hasTable('repair_shop_service_package')
                && $shop->servicePackages()->count() === 0) {
                $this->onboarding->syncShopFixedPackages($shop, true, array_map('intval', $profile->offered_package_ids));
            }
        }

        AuditLog::create([
            'actor_id' => auth()->id(),
            'action' => 'vendor_approved',
            'target_resource' => "vendor_profiles:{$profile->id}",
            'payload_before' => ['verification_status' => $previousStatus],
            'payload_after' => ['verification_status' => 'approved', 'shop_name' => $profile->shop_name],
            'ip_address' => request()->ip() ?? '127.0.0.1',
        ]);

        $msg = $requiresPostApprovalSetup
            ? "Approved '{$profile->shop_name}'! The vendor can now complete shop pricing & services setup to go live."
            : "Approved '{$profile->shop_name}'! Its repair storefront is now verified and publicly searchable across Meramot.";

        return redirect()->back()->with('success', $msg);
    }

    /**
     * Admin Web Action: Reject vendor onboarding application with mandatory reason.
     * Route: POST /admin/vendors/{id}/reject
     */
    public function reject(Request $request, $id)
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:500',
        ]);

        $profile = VendorProfile::with(['user', 'shops'])->findOrFail($id);
        $previousStatus = $profile->verification_status;

        $profile->update([
            'verification_status' => 'rejected',
            'rejection_reason' => $validated['rejection_reason'],
            'rejected_at' => now(),
            'rejection_visible_until' => now()->addDays(7),
            'reviewed_by_admin_id' => $request->user()?->id,
            'reviewed_at' => now(),
        ]);

        RepairShop::where('vendor_profile_id', $profile->id)->update([
            'is_active' => false,
            'is_public' => false,
            'setup_complete' => false,
            'accepts_direct_orders' => false,
        ]);

        $notifyEmail = $profile->business_email ?: $profile->user?->email;
        if (!empty($notifyEmail)) {
            app(GmailApiService::class)->sendVendorRejectionEmail(
                $notifyEmail,
                $profile->owner_name ?: ($profile->user?->name ?? 'Vendor Applicant'),
                $profile->shop_name,
                $validated['rejection_reason']
            );
        }

        AuditLog::create([
            'actor_id' => $request->user()?->id,
            'action' => $previousStatus === 'approved' ? 'vendor_revoked' : 'vendor_rejected',
            'target_resource' => "vendor_profiles:{$profile->id}",
            'payload_before' => ['verification_status' => $previousStatus],
            'payload_after' => ['verification_status' => 'rejected', 'rejection_reason' => $validated['rejection_reason']],
            'ip_address' => $request->ip() ?? '127.0.0.1',
        ]);

        $actionLabel = $previousStatus === 'approved'
            ? "Revoked approval for '{$profile->shop_name}', unpublished its storefronts, and sent remediation notice."
            : "Rejected vendor application '{$profile->shop_name}' and sent remediation notes to applicant.";

        return redirect()->back()->with('warning', $actionLabel);
    }

    /**
     * Admin Web Action: Change vendor application status to any lifecycle state
     * (`pending`, `under_review`, `approved`, `rejected`).
     * Route: POST /admin/vendors/{id}/status
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,under_review,approved,rejected',
            'rejection_reason' => 'required_if:status,rejected|nullable|string|max:500',
        ]);

        $newStatus = $validated['status'];

        if ($newStatus === 'approved') {
            return $this->approve($id);
        }

        if ($newStatus === 'rejected') {
            return $this->reject($request, $id);
        }

        $profile = VendorProfile::with(['user', 'shops'])->findOrFail($id);
        $previousStatus = $profile->verification_status;

        $profile->update([
            'verification_status' => $newStatus,
            'rejection_reason' => null,
            'rejected_at' => null,
            'rejection_visible_until' => null,
            'reviewed_by_admin_id' => $request->user()?->id,
            'reviewed_at' => now(),
        ]);

        RepairShop::where('vendor_profile_id', $profile->id)->update([
            'is_active' => false,
            'is_public' => false,
            'accepts_direct_orders' => false,
        ]);

        AuditLog::create([
            'actor_id' => $request->user()?->id,
            'action' => 'vendor_status_' . $newStatus,
            'target_resource' => "vendor_profiles:{$profile->id}",
            'payload_before' => ['verification_status' => $previousStatus],
            'payload_after' => ['verification_status' => $newStatus, 'shop_name' => $profile->shop_name],
            'ip_address' => $request->ip() ?? '127.0.0.1',
        ]);

        $statusLabel = strtoupper(str_replace('_', ' ', $newStatus));

        return redirect()->back()->with(
            'success',
            "Updated '{$profile->shop_name}' application status to {$statusLabel}."
        );
    }

    /**
     * Admin Web Action: Permanently delete a vendor application (Pending/Rejected/Test).
     * Route: DELETE /admin/vendors/{id}
     */
    public function destroy(Request $request, $id)
    {
        $profile = VendorProfile::with(['user', 'shops'])->findOrFail($id);
        $shopName = $profile->shop_name;
        $previousStatus = $profile->verification_status;

        DB::transaction(function () use ($profile, $request, $shopName, $previousStatus) {
            foreach ($profile->shops as $shop) {
                DB::table('shop_staff')->where('shop_id', $shop->id)->delete();
                ShopService::where('shop_id', $shop->id)->delete();
                $shop->delete();
            }

            if ($profile->user && $profile->user->role === 'vendor') {
                $profile->user->forceFill(['role' => 'customer'])->save();
            }

            $profileId = $profile->id;
            $profile->delete();

            AuditLog::create([
                'actor_id' => $request->user()?->id,
                'action' => 'vendor_application_deleted',
                'target_resource' => "vendor_profiles:{$profileId}",
                'payload_before' => ['verification_status' => $previousStatus, 'shop_name' => $shopName],
                'payload_after' => ['deleted' => true],
                'ip_address' => $request->ip() ?? '127.0.0.1',
            ]);
        });

        return redirect()->back()->with(
            'warning',
            "Deleted vendor application '{$shopName}' and removed its draft storefront records."
        );
    }

    /**
     * Admin Web Action: Toggle homepage Featured status for a verified RepairShop.
     * Route: POST /admin/vendors/shops/{shopId}/toggle-featured
     */
    public function toggleFeatured($shopId)
    {
        $shop = RepairShop::with('vendorProfile')->findOrFail($shopId);
        $newFeatured = !$shop->is_featured;

        $updates = [
            'is_featured' => $newFeatured,
            'featured_at' => $newFeatured ? now() : null,
        ];

        // If an Admin explicitly features an approved vendor's shop, ensure it is
        // immediately active & publicly discoverable in Featured Shops and /shops search.
        if ($newFeatured && $shop->vendorProfile?->verification_status === 'approved') {
            $updates['is_active'] = true;
            $updates['is_public'] = true;
        }

        $shop->update($updates);

        $stateLabel = $shop->is_featured ? 'added to' : 'removed from';

        return redirect()->back()->with(
            'success',
            "'{$shop->name}'" . ($shop->display_branch_tag ? " [{$shop->display_branch_tag}]" : '') . " {$stateLabel} Homepage Featured Shops."
        );
    }

    /**
     * API action to verify/approve, mark under_review, or reject vendor profile.
     * Route: POST /api/vendors/{id}/verify
     */
    public function verify(Request $request, $id)
    {
        $profile = VendorProfile::with(['user', 'shops'])->findOrFail($id);
        $previousStatus = $profile->verification_status;
        $action = strtolower((string) $request->input('action', 'approve'));

        $status = match ($action) {
            'approve', 'approved' => 'approved',
            'under_review', 'review' => 'under_review',
            'pending' => 'pending',
            default => 'rejected',
        };
        $isApproved = $status === 'approved';
        $isRejected = $status === 'rejected';
        $reason = $isRejected ? ($request->input('reason') ?: $request->input('rejection_reason') ?: 'Trade credentials require verification.') : null;

        $profile->update([
            'verification_status' => $status,
            'rejection_reason' => $reason,
            'rejected_at' => $isRejected ? now() : null,
            'rejection_visible_until' => $isRejected ? now()->addDays(7) : null,
            'reviewed_by_admin_id' => $request->user()?->id,
            'reviewed_at' => now(),
        ]);

        if ($isApproved) {
            foreach ($profile->shops as $shop) {
                $alreadyConfigured = $shop->inspection_fee !== null
                    && $shop->base_labor_fee !== null
                    && !empty($shop->address);

                $shop->update([
                    'is_active' => $alreadyConfigured,
                    'is_public' => $alreadyConfigured,
                    'setup_complete' => $alreadyConfigured,
                    'accepts_direct_orders' => $alreadyConfigured,
                ]);
            }
        } else {
            RepairShop::where('vendor_profile_id', $profile->id)->update([
                'is_active' => false,
                'is_public' => false,
                'setup_complete' => false,
                'accepts_direct_orders' => false,
            ]);
        }

        AuditLog::create([
            'actor_id' => $request->user()?->id,
            'action' => 'vendor_' . $status,
            'target_resource' => "vendor_profiles:{$profile->id}",
            'payload_before' => ['verification_status' => $previousStatus],
            'payload_after' => ['verification_status' => $status, 'rejection_reason' => $reason],
            'ip_address' => $request->ip() ?? '127.0.0.1',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Vendor profile has been {$status}.",
            'data' => $profile->fresh('shops'),
        ]);
    }

    /**
     * Inline Admin Document Preview Endpoint for Vendor Profiles
     * Route: GET /admin/vendors/{id}/document/{type}
     */
    public function viewDocument($id, string $type)
    {
        $profile = VendorProfile::with('shops')->findOrFail($id);
        $primaryShop = $profile->shops->sortBy('id')->first();

        $raw = match ($type) {
            'logo' => $profile->logo_url ?: $primaryShop?->logo_url,
            'document' => $profile->documents_path,
            default => null,
        };

        if (!$raw) {
            abort(404, 'Document not uploaded for this vendor application.');
        }

        if (preg_match('/^data:([^;,]+);base64,(.+)$/is', $raw, $matches)) {
            $mime = strtolower(trim($matches[1]));
            if ($mime === 'image/jpg' || $mime === 'image/pjpeg') {
                $mime = 'image/jpeg';
            }

            $allowedMimes = [
                'image/jpeg',
                'image/png',
                'image/webp',
                'image/gif',
                'image/avif',
                'application/pdf',
            ];
            if (!in_array($mime, $allowedMimes, true)) {
                abort(415, 'Unsupported document media type.');
            }

            $binary = base64_decode($matches[2], true);
            if ($binary === false) {
                abort(422, 'Corrupted document data.');
            }

            return response($binary, 200)
                ->header('Content-Type', $mime)
                ->header('Content-Disposition', 'inline; filename="vendor-' . $profile->id . '-' . $type . '"')
                ->header('X-Content-Type-Options', 'nosniff')
                ->header('Content-Security-Policy', "default-src 'none'; sandbox");
        }

        if (!$this->onboarding->isSafeRedirectDocumentUrl($raw)) {
            abort(400, 'Invalid document URL.');
        }

        return redirect($raw);
    }
}
