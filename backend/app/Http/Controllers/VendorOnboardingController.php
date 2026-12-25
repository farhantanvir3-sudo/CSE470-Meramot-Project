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
    private const NON_SERVICE_TAG_WORDS = [
        'laptop', 'phone', 'tablet', 'console', 'printer', 'smartwatch', 'student discount', 'pickup service',
    ];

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

        $availablePackages = $this->activePlatformPackages();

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
            throw ValidationException::withMessages([
                'phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        $cleanNid = InputSanitizer::sanitizeDigits($validated['nid_number'] ?? null);
        if ($cleanNid !== null && !InputSanitizer::isValidNid($cleanNid)) {
            throw ValidationException::withMessages([
                'nid_number' => 'National ID must be 10, 13, or 17 digits (numbers only).',
            ]);
        }

        $email = strtolower(trim($validated['business_email']));

        $emailTakenByUser = User::where('email', $email)
            ->when($isEditMode && $authUser, fn ($q) => $q->where('id', '!=', $authUser->id))
            ->exists();
        $emailTakenByVendor = VendorProfile::where('business_email', $email)
            ->when($isEditMode && $existingProfile, fn ($q) => $q->where('id', '!=', $existingProfile->id))
            ->exists();

        if ($emailTakenByUser || $emailTakenByVendor) {
            throw ValidationException::withMessages([
                'business_email' => 'An account or vendor application with this email already exists. Please sign in instead.',
            ]);
        }

        $lat = (float) $validated['shop_latitude'];
        $lng = (float) $validated['shop_longitude'];
        $resolvedGeo = BangladeshLocationResolver::resolve($lat, $lng);

        $city = !empty($validated['city'])
            ? BangladeshLocationResolver::normalizeCity($validated['city'])
            : $resolvedGeo['city'];
        $area = !empty($validated['area'])
            ? trim($validated['area'])
            : $resolvedGeo['area'];

        $gpsAddress = trim((string) ($validated['gps_address'] ?? ''));
        if ($gpsAddress === '') {
            $gpsAddress = "{$area}, {$city}";
        }

        $sameAsGps = $request->boolean('same_as_gps_location');
        $vendorAddress = trim((string) ($validated['shop_address'] ?? ''));
        if ($sameAsGps) {
            $vendorAddress = $gpsAddress;
        }

        $isBranched = $request->boolean('is_branched');
        $branchName = $isBranched
            ? (trim((string) ($validated['branch_name'] ?? '')) ?: "{$area} Main Branch")
            : null;

        $rawSpecialties = $validated['specialties'] ?? [];
        if (is_string($rawSpecialties)) {
            $specialties = array_values(array_filter(array_map('trim', explode(',', $rawSpecialties))));
        } elseif (is_array($rawSpecialties)) {
            $specialties = array_values(array_filter(array_map('trim', $rawSpecialties)));
        } else {
            $specialties = [];
        }
        if (empty($specialties)) {
            $specialties = ['Smartphone Repair', 'Laptop Repair'];
        }

        $pkgOpt = $this->normalizePackageOptIn($request);

        $courierPickup = $request->boolean('courier_pickup');
        $inShopRepair = $request->boolean('in_shop_repair');
        $spareParts = $request->boolean('spare_parts');
        $hasFixedPackages = $pkgOpt['provided']
            ? (bool) $pkgOpt['provides_fixed_packages']
            : (bool) ($existingProfile?->provides_fixed_packages ?? false);

        if (!$courierPickup && !$inShopRepair && !$spareParts && !$hasFixedPackages) {
            throw ValidationException::withMessages([
                'services' => 'Please select at least one store capability: Courier pickup, In-shop repair, Spare parts wholesaler, or Fixed-price repair packages.',
            ]);
        }

        $serviceCategories = array_values(array_filter([
            $courierPickup ? 'COURIER_PICKUP' : null,
            $inShopRepair ? 'IN_SHOP_REPAIR' : null,
            $spareParts ? 'SPARE_PARTS' : null,
        ]));

        $logoUrl = $existingProfile?->logo_url;
        if ($request->hasFile('logo')) {
            $logoUrl = MediaUploadService::fromRequest($request, 'logo', $logoUrl, 1000, 84);
        } elseif ($request->boolean('remove_logo')) {
            $logoUrl = null;
        } elseif (array_key_exists('logo_url', $validated) && $validated['logo_url'] !== null) {
            $candidateLogo = trim((string) $validated['logo_url']);
            $logoUrl = $this->isSafeAssetUrl($candidateLogo) ? $candidateLogo : $logoUrl;
        }

        $documentsPath = $existingProfile?->documents_path;
        if ($request->hasFile('verification_document')) {
            $documentsPath = MediaUploadService::fromRequest($request, 'verification_document', $documentsPath);
        } elseif ($request->boolean('remove_document')) {
            $documentsPath = null;
        }

        if (!$isEditMode) {
            AuthController::clearTransientAuthSession($request);
        }

        $profile = DB::transaction(function () use (
            $isEditMode, $authUser, $existingProfile, $validated, $email, $cleanPhone, $cleanNid,
            $lat, $lng, $city, $area, $gpsAddress, $vendorAddress, $sameAsGps,
            $isBranched, $branchName, $specialties, $courierPickup, $inShopRepair, $spareParts,
            $serviceCategories, $logoUrl, $documentsPath, $pkgOpt
        ) {
            if ($isEditMode && $authUser && $existingProfile) {
                $authUser->update([
                    'name' => trim($validated['owner_name']),
                    'email' => $email,
                    'phone' => $cleanPhone,
                ]);
                $vendorUser = $authUser;
            } else {
                // If someone was signed in as a customer when applying with a brand-new vendor email, log out first
                if (Auth::check()) {
                    Auth::logout();
                }

                $baseUser = Str::slug(explode('@', $email)[0] ?: $validated['shop_name'], '_') ?: 'vendor';
                $username = $baseUser;
                $counter = 1;
                while (User::where('username', $username)->exists()) {
                    $username = $baseUser . '_' . $counter++;
                }

                $vendorUser = User::create([
                    'username' => $username,
                    'name' => trim($validated['owner_name']),
                    'email' => $email,
                    'auth_provider' => 'local',
                    'password' => Hash::make($validated['password']),
                    'phone' => $cleanPhone,
                    'role' => 'vendor',
                    'is_email_verified' => false,
                    'is_phone_verified' => false,
                    'status' => 'active',
                    'is_active' => true,
                ]);
            }

            $profileData = [
                'owner_name' => trim($validated['owner_name']),
                'business_email' => $email,
                'phone' => $cleanPhone,
                'shop_name' => trim($validated['shop_name']),
                'brand_name' => trim($validated['shop_name']),
                'is_branched' => $isBranched,
                'business_license_no' => !empty($validated['business_license_no']) ? trim($validated['business_license_no']) : null,
                'nid_number' => $cleanNid,
                'shop_address' => $vendorAddress !== '' ? $vendorAddress : null,
                'gps_address' => $gpsAddress,
                'same_as_gps_location' => ($vendorAddress !== '' && $vendorAddress === $gpsAddress) && $sameAsGps,
                'city' => $city,
                'area' => $area,
                'shop_latitude' => $lat,
                'shop_longitude' => $lng,
                'categories' => $specialties,
                'specialties' => $specialties,
                'courier_pickup' => $courierPickup,
                'in_shop_repair' => $inShopRepair,
                'spare_parts' => $spareParts,
                'notes' => !empty($validated['notes']) ? trim($validated['notes']) : null,
                'logo_url' => $logoUrl,
                'documents_path' => $documentsPath,
                'verification_status' => 'pending',
                'warranty_agreement_accepted' => true,
                'warranty_agreement_accepted_at' => $existingProfile?->warranty_agreement_accepted_at ?? now(),
                'rejection_reason' => null,
                'rejected_at' => null,
                'rejection_visible_until' => null,
                'reviewed_by_admin_id' => null,
                'reviewed_at' => null,
                'commission_rate' => 10.00,
                'rating' => 0.00,
                'notify_sms_enabled' => $existingProfile?->hasActiveSmsLeadSubscription()
                    ? (bool) $existingProfile->notify_sms_enabled
                    : false,
                'notify_email_enabled' => true,
                'notify_in_app_enabled' => true,
                'sms_lead_subscription_expires_at' => $existingProfile?->sms_lead_subscription_expires_at,
                'sms_lead_plan_code' => $existingProfile?->sms_lead_plan_code,
            ];

            if ($pkgOpt['provided']) {
                $profileData['provides_fixed_packages'] = $pkgOpt['provides_fixed_packages'];
                $profileData['offered_package_ids'] = $pkgOpt['package_ids'];
            }

            $savedProfile = VendorProfile::updateOrCreate(
                ['user_id' => $vendorUser->id],
                $profileData
            );

            $primaryShop = RepairShop::where('vendor_profile_id', $savedProfile->id)->orderBy('id')->first();
            $baseSlug = Str::slug($validated['shop_name'] . ($branchName ? '-' . $branchName : '')) ?: ('vendor-shop-' . $savedProfile->id);

            $shopPayload = [
                'name' => trim($validated['shop_name']),
                'is_branch' => $isBranched,
                'branch_name' => $branchName,
                'description' => !empty($validated['notes']) ? trim($validated['notes']) : null,
                'logo_url' => $logoUrl,
                'address' => $vendorAddress !== '' ? $vendorAddress : null,
                'gps_address' => $gpsAddress,
                'same_as_gps_location' => ($vendorAddress !== '' && $vendorAddress === $gpsAddress) && $sameAsGps,
                'city' => $city,
                'area' => $area,
                'latitude' => $lat,
                'longitude' => $lng,
                'phone' => $cleanPhone,
                'email' => $email,
                'categories' => $serviceCategories,
                'specialties' => $specialties,
                'supports_pickup' => $courierPickup,
                'supports_onsite_repair' => $inShopRepair,
                'free_delivery' => false,
                'inspection_fee' => null,
                'base_labor_fee' => null,
                'is_active' => false,
                'is_public' => false,
                'setup_complete' => false,
                'accepts_direct_orders' => false,
            ];

            if ($primaryShop) {
                $primaryShop->update($shopPayload);
            } else {
                $slug = $baseSlug;
                if (RepairShop::where('slug', $slug)->exists()) {
                    $slug .= '-' . strtolower(Str::random(5));
                }
                $primaryShop = RepairShop::create(array_merge($shopPayload, [
                    'vendor_profile_id' => $savedProfile->id,
                    'slug' => $slug,
                    'rating' => 0.00,
                    'review_count' => 0,
                ]));
            }

            if ($pkgOpt['provided']) {
                $this->syncShopFixedPackages(
                    $primaryShop,
                    $pkgOpt['provides_fixed_packages'],
                    $pkgOpt['package_ids']
                );
            }

            DB::table('shop_staff')->updateOrInsert(
                ['shop_id' => $primaryShop->id, 'user_id' => $vendorUser->id],
                [
                    'role' => 'OWNER',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            return $savedProfile;
        });

        app(\App\Services\NotificationHubService::class)->notifyAdmins(
            sourceKey: 'vendor_applications',
            type: 'VENDOR_APPLICATION',
            title: $isEditMode
                ? "Vendor Application Updated: {$profile->shop_name}"
                : "New Vendor Application: {$profile->shop_name}",
            message: "{$profile->owner_name} ({$profile->area}, {$profile->city}) submitted workshop verification.",
            actionUrl: '/admin/vendors/pending'
        );

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => $isEditMode
                    ? 'Vendor application updated and resubmitted for review'
                    : 'Vendor application submitted successfully',
                'application' => $profile->fresh('shops'),
            ], $isEditMode ? 200 : 201);
        }

        if ($isEditMode) {
            return redirect()
                ->route('vendor.status')
                ->with('success', 'Your vendor application has been updated and resubmitted for admin review.');
        }

        return redirect()->route('vendor.apply.success', ['id' => $profile->id]);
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
        $availablePackages = $this->activePlatformPackages();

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
            throw ValidationException::withMessages([
                'phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        $courierPickup = $request->boolean('courier_pickup');
        $inShopRepair = $request->boolean('in_shop_repair');
        $spareParts = $request->boolean('spare_parts');
        $pkgOpt = $this->normalizePackageOptIn($request);
        $hasFixedPackages = ($pkgOpt['provided'] && $pkgOpt['provides_fixed_packages'])
            || ($profile->provides_fixed_packages && !$pkgOpt['provided']);

        if (!$courierPickup && !$inShopRepair && !$spareParts && !$hasFixedPackages) {
            throw ValidationException::withMessages([
                'services' => 'Please select at least one store capability (Courier Pickup, In-Shop Repair, Spare Parts Store, or Fixed-Price Repair Packages).',
            ]);
        }

        $offersRepairs = $courierPickup || $inShopRepair || $hasFixedPackages;
        if (
            $offersRepairs
            && (
                !isset($validated['inspection_fee'])
                || $validated['inspection_fee'] === ''
                || !isset($validated['base_labor_fee'])
                || $validated['base_labor_fee'] === ''
            )
        ) {
            throw ValidationException::withMessages([
                'inspection_fee' => 'Please enter inspection and base labor fees for repair services (enter 0 if complimentary).',
            ]);
        }

        $inspectionFee = $offersRepairs
            ? (float) $validated['inspection_fee']
            : (float) ($validated['inspection_fee'] ?? 0);
        $baseLaborFee = $offersRepairs
            ? (float) $validated['base_labor_fee']
            : (float) ($validated['base_labor_fee'] ?? 0);

        $serviceCategories = array_values(array_filter([
            $courierPickup ? 'COURIER_PICKUP' : null,
            $inShopRepair ? 'IN_SHOP_REPAIR' : null,
            $spareParts ? 'SPARE_PARTS' : null,
        ]));

        $firstShop = $profile->shops->sortBy('id')->first();
        $requestedShopId = !empty($validated['shop_id']) ? (int) $validated['shop_id'] : null;
        $primaryShop = $requestedShopId
            ? ($profile->shops->firstWhere('id', $requestedShopId) ?? $firstShop)
            : $firstShop;
        $isEditingFirstShop = !$primaryShop || !$firstShop || (int) $primaryShop->id === (int) $firstShop->id;

        $lat = isset($validated['latitude']) && $validated['latitude'] !== ''
            ? (float) $validated['latitude']
            : (float) ($primaryShop?->latitude ?? $profile->shop_latitude ?? 23.7937);
        $lng = isset($validated['longitude']) && $validated['longitude'] !== ''
            ? (float) $validated['longitude']
            : (float) ($primaryShop?->longitude ?? $profile->shop_longitude ?? 90.4066);
        $resolvedGeo = BangladeshLocationResolver::resolve($lat, $lng);

        $city = !empty($validated['city'])
            ? BangladeshLocationResolver::normalizeCity($validated['city'])
            : $resolvedGeo['city'];
        $area = !empty($validated['area'])
            ? trim($validated['area'])
            : $resolvedGeo['area'];

        $address = trim($validated['address']);
        $sameAsGps = $request->boolean('same_as_gps_location');
        $gpsAddress = !empty($validated['gps_address'])
            ? trim($validated['gps_address'])
            : ($sameAsGps ? $address : ($primaryShop?->gps_address ?: $address));
        if ($sameAsGps) {
            $gpsAddress = $address;
        }

        $logoUrl = MediaUploadService::fromRequest($request, 'logo', $primaryShop?->logo_url ?: $profile->logo_url, 1000, 84);
        $bannerUrl = MediaUploadService::fromRequest($request, 'banner', $primaryShop?->banner_url, 1400, 82);

        $skillTags = array_values(array_filter(array_map(fn ($t) => trim((string) $t), $validated['skill_tags'] ?? [])));
        $onboardingTags = self::onboardingSpecialtyTags($profile);

        // Parse vendor-defined fixed-price services & packages.
        // Accepted formats: "Name|price|description", "Name|price", "Name (৳price)", or "Name".
        $parsedServices = [];
        foreach ($skillTags as $rawTag) {
            $svcName = $rawTag;
            $svcPrice = null;
            $svcDescription = null;

            if (str_contains($svcName, '|')) {
                $parts = explode('|', $svcName, 3);
                $svcName = trim($parts[0]);
                $rawPrice = preg_replace('/[^\d.]/', '', trim($parts[1] ?? ''));
                if ($rawPrice !== '' && is_numeric($rawPrice)) {
                    $svcPrice = (float) $rawPrice;
                }
                $svcDescription = isset($parts[2]) && trim($parts[2]) !== '' ? Str::limit(trim($parts[2]), 400, '') : null;
            } elseif (preg_match('/^(.*?)\s*\(\s*(?:৳|BDT|Tk\.?)?\s*([\d,]+(?:\.\d+)?)\s*\)\s*$/iu', $svcName, $matches)) {
                $svcName = trim($matches[1]);
                $rawPrice = str_replace(',', '', $matches[2]);
                if (is_numeric($rawPrice)) {
                    $svcPrice = (float) $rawPrice;
                }
            }

            $svcName = Str::limit($svcName, 150, '');
            if ($svcName === '' || in_array(strtolower($svcName), self::NON_SERVICE_TAG_WORDS, true)) {
                continue;
            }
            $key = strtolower($svcName);
            if (isset($parsedServices[$key])) {
                continue;
            }
            $parsedServices[$key] = ['name' => $svcName, 'price' => $svcPrice, 'description' => $svcDescription];
        }
        $parsedServices = array_values($parsedServices);

        // Shop specialties = onboarding tags + published service names (used for search & discovery).
        $shopSpecialties = [];
        foreach (array_merge($onboardingTags, array_column($parsedServices, 'name')) as $spec) {
            $exists = false;
            foreach ($shopSpecialties as $existing) {
                if (strcasecmp($existing, $spec) === 0) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $shopSpecialties[] = $spec;
            }
        }

        $shop = null;

        DB::transaction(function () use (
            $user, $profile, $primaryShop, $isEditingFirstShop, $request, $validated, $cleanPhone,
            $address, $gpsAddress, $sameAsGps, $city, $area, $lat, $lng, $courierPickup,
            $inShopRepair, $spareParts, $offersRepairs, $inspectionFee, $baseLaborFee,
            $pkgOpt, $serviceCategories, $skillTags, $logoUrl, $bannerUrl,
            $parsedServices, $shopSpecialties, &$shop
        ) {
            $user->update([
                'phone' => $cleanPhone,
                'status' => 'active',
                'is_active' => true,
            ]);

            if ($isEditingFirstShop) {
                $profile->update([
                    'shop_name' => trim($validated['shop_name']),
                    'brand_name' => trim($validated['shop_name']),
                    'phone' => $cleanPhone,
                    'shop_address' => $address,
                    'gps_address' => $gpsAddress,
                    'same_as_gps_location' => ($address === $gpsAddress) && $sameAsGps,
                    'city' => $city,
                    'area' => $area,
                    'shop_latitude' => $lat,
                    'shop_longitude' => $lng,
                    'courier_pickup' => $courierPickup,
                    'in_shop_repair' => $inShopRepair,
                    'spare_parts' => $spareParts,
                    'notes' => !empty($validated['description']) ? trim($validated['description']) : $profile->notes,
                    'logo_url' => $logoUrl,
                ]);
            } else {
                $profile->update([
                    'courier_pickup' => $courierPickup,
                    'in_shop_repair' => $inShopRepair,
                    'spare_parts' => $spareParts,
                ]);
            }

            $shopData = [
                'name' => trim($validated['shop_name']),
                'description' => !empty($validated['description']) ? trim($validated['description']) : ($offersRepairs ? "Verified electronic repair workshop in {$area}, {$city}." : "Verified spare parts store in {$area}, {$city}."),
                'logo_url' => $logoUrl,
                'banner_url' => $bannerUrl,
                'phone' => $cleanPhone,
                'email' => $profile->business_email ?: $user->email,
                'address' => $address,
                'gps_address' => $gpsAddress,
                'same_as_gps_location' => ($address === $gpsAddress) && $sameAsGps,
                'city' => $city,
                'area' => $area,
                'latitude' => $lat,
                'longitude' => $lng,
                'categories' => $serviceCategories,
                'specialties' => $shopSpecialties,
                'supports_pickup' => $courierPickup,
                'supports_onsite_repair' => $inShopRepair,
                'free_delivery' => $courierPickup ? ($primaryShop->free_delivery ?? false) : false,
                'inspection_fee' => $inspectionFee,
                'base_labor_fee' => $baseLaborFee,
                'pickup_fee' => $courierPickup && isset($validated['pickup_fee']) && $validated['pickup_fee'] !== '' ? (float) $validated['pickup_fee'] : null,
                'express_fee' => $courierPickup && isset($validated['express_fee']) && $validated['express_fee'] !== '' ? (float) $validated['express_fee'] : null,
                'is_active' => true,
                'is_public' => true,
                'setup_complete' => true,
                'accepts_direct_orders' => true,
            ];

            $defaultOffer = (!$offersRepairs && $spareParts)
                ? 'Verified Spare Parts Store'
                : ('Inspection ৳' . (int) round($inspectionFee));
            if (
                $primaryShop === null
                || $primaryShop->offer_summary === null
                || str_starts_with((string) $primaryShop->offer_summary, 'Inspection ৳')
                || $primaryShop->offer_summary === 'Verified Spare Parts Store'
            ) {
                $shopData['offer_summary'] = $defaultOffer;
            }

            if ($primaryShop) {
                $primaryShop->update($shopData);
                $shop = $primaryShop;
            } else {
                $slug = Str::slug($validated['shop_name']) ?: ('shop-' . $profile->id);
                if (RepairShop::where('slug', $slug)->exists()) {
                    $slug .= '-' . $profile->id;
                }
                $shop = RepairShop::create(array_merge($shopData, [
                    'vendor_profile_id' => $profile->id,
                    'slug' => $slug,
                    'rating' => 0.00,
                    'review_count' => 0,
                ]));
            }

            // Sync vendor-defined fixed-price services & packages into `shop_services`.
            // Items removed by the vendor are deactivated (not deleted) to preserve order history.
            $keptSlugs = [];
            foreach ($parsedServices as $idx => $svc) {
                $svcSlug = Str::slug($svc['name']) ?: ('service-' . ($idx + 1));
                if (in_array($svcSlug, $keptSlugs, true)) {
                    continue;
                }
                $keptSlugs[] = $svcSlug;

                ShopService::updateOrCreate(
                    ['shop_id' => $shop->id, 'slug' => $svcSlug],
                    [
                        'name' => $svc['name'],
                        'short_description' => $svc['description'],
                        'pricing_type' => $svc['price'] !== null ? 'FIXED' : 'INSPECTION_REQUIRED',
                        'base_price' => $svc['price'],
                        'includes_pickup' => $courierPickup,
                        'sort_order' => $idx,
                        'is_active' => true,
                    ]
                );
            }

            ShopService::where('shop_id', $shop->id)
                ->when(!empty($keptSlugs), fn ($q) => $q->whereNotIn('slug', $keptSlugs))
                ->update(['is_active' => false]);

            if ($pkgOpt['provided']) {
                $profile->update([
                    'provides_fixed_packages' => $pkgOpt['provides_fixed_packages'],
                    'offered_package_ids' => $pkgOpt['package_ids'],
                ]);
                $this->syncShopFixedPackages(
                    $shop,
                    $pkgOpt['provides_fixed_packages'],
                    $pkgOpt['package_ids']
                );
            }

            if ($request->boolean('sync_pricing_all_branches') && $profile->shops->count() > 1) {
                $sharedRates = [
                    'inspection_fee' => $inspectionFee,
                    'base_labor_fee' => $baseLaborFee,
                    'pickup_fee' => $courierPickup && isset($validated['pickup_fee']) && $validated['pickup_fee'] !== '' ? (float) $validated['pickup_fee'] : null,
                    'express_fee' => $courierPickup && isset($validated['express_fee']) && $validated['express_fee'] !== '' ? (float) $validated['express_fee'] : null,
                ];
                $otherBranches = $profile->shops()->where('id', '!=', $shop->id)->get();
                foreach ($otherBranches as $otherBranch) {
                    $branchUpdate = $sharedRates;
                    if (
                        $otherBranch->offer_summary === null
                        || str_starts_with((string) $otherBranch->offer_summary, 'Inspection ৳')
                        || $otherBranch->offer_summary === 'Verified Spare Parts Store'
                    ) {
                        $branchUpdate['offer_summary'] = $defaultOffer;
                    }
                    $otherBranch->update($branchUpdate);
                    if ($pkgOpt['provided']) {
                        $this->syncShopFixedPackages(
                            $otherBranch,
                            $pkgOpt['provides_fixed_packages'],
                            $pkgOpt['package_ids']
                        );
                    }
                }
            }
        });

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

        $availablePackages = $this->activePlatformPackages();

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
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Administrators and delivery agents cannot submit vendor onboarding applications.',
                    ], 403);
                }

                abort(403, 'Administrators and delivery agents cannot submit vendor onboarding applications.');
            }

            $existingApproved = VendorProfile::where('user_id', $authUser->id)
                ->where('verification_status', 'approved')
                ->exists();
            if ($existingApproved) {
                if ($isJsonRequest) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Your vendor profile is already approved and cannot be reset via onboarding.',
                    ], 403);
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
            throw ValidationException::withMessages([
                'owner_phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        $cleanNid = InputSanitizer::sanitizeDigits($validated['nid_number']);
        if (!InputSanitizer::isValidNid($cleanNid)) {
            throw ValidationException::withMessages([
                'nid_number' => 'National ID must be 10, 13, or 17 digits (numbers only).',
            ]);
        }

        $pkgOpt = $this->normalizePackageOptIn($request);
        $hasExplicitFulfillment = $request->hasAny(['courier_pickup', 'in_shop_repair', 'spare_parts']);
        $courierPickup = $hasExplicitFulfillment ? $request->boolean('courier_pickup') : true;
        $inShopRepair = $hasExplicitFulfillment ? $request->boolean('in_shop_repair') : true;
        $spareParts = $hasExplicitFulfillment ? $request->boolean('spare_parts') : false;

        if ($hasExplicitFulfillment && !$courierPickup && !$inShopRepair && !$spareParts && !$pkgOpt['provides_fixed_packages']) {
            throw ValidationException::withMessages([
                'services' => 'Please select at least one store capability (Courier Pickup, In-Shop Repair, Spare Parts Store, or Fixed-Price Repair Packages).',
            ]);
        }

        $serviceCategories = array_values(array_filter([
            $courierPickup ? 'COURIER_PICKUP' : null,
            $inShopRepair ? 'IN_SHOP_REPAIR' : null,
            $spareParts ? 'SPARE_PARTS' : null,
        ]));
        $offersRepairs = $courierPickup || $inShopRepair || $pkgOpt['provides_fixed_packages'];

        $sameAsGps = $request->boolean('same_as_gps_location');
        $gpsAddress = trim((string) ($validated['gps_address'] ?? ''));
        $vendorAddress = trim((string) ($validated['shop_address'] ?? ''));

        if ($sameAsGps) {
            $effectiveAddress = $gpsAddress !== '' ? $gpsAddress : $vendorAddress;
            if ($effectiveAddress === '') {
                throw ValidationException::withMessages([
                    'gps_address' => 'Please pin a GPS location on the map or provide a shop address.',
                ]);
            }
            $gpsAddress = $effectiveAddress;
            $vendorAddress = $effectiveAddress;
        } else {
            if ($vendorAddress === '') {
                throw ValidationException::withMessages([
                    'shop_address' => 'Please enter your public vendor-provided shop address (or tick "Same as GPS location").',
                ]);
            }
            if ($gpsAddress === '') {
                $gpsAddress = $vendorAddress;
            }
        }

        $lat = isset($validated['shop_latitude']) ? (float) $validated['shop_latitude'] : 23.7937;
        $lng = isset($validated['shop_longitude']) ? (float) $validated['shop_longitude'] : 90.4066;
        $resolvedGeo = BangladeshLocationResolver::resolve($lat, $lng);

        $city = !empty($validated['city'])
            ? BangladeshLocationResolver::normalizeCity($validated['city'])
            : $resolvedGeo['city'];
        $area = !empty($validated['area'])
            ? trim($validated['area'])
            : $resolvedGeo['area'];

        $isBranched = $request->boolean('is_branched');
        $branchName = $isBranched
            ? (trim((string) ($validated['branch_name'] ?? '')) ?: "{$area} Main Branch")
            : null;

        $user = $request->user();
        if (!$user) {
            $applicantEmail = !empty($validated['owner_email'])
                ? strtolower(trim($validated['owner_email']))
                : ('vendor.' . Str::slug($validated['shop_name']) . '.' . strtolower(Str::random(4)) . '@meramot.applicant');

            if (User::whereRaw('LOWER(email) = ?', [$applicantEmail])->where('status', '!=', 'deleted')->exists()) {
                throw ValidationException::withMessages([
                    'owner_email' => 'An account with this email already exists. Sign in first before updating your vendor profile.',
                ]);
            }

            $user = User::create([
                'email' => $applicantEmail,
                'name' => trim($validated['owner_name'] ?? ($validated['shop_name'] . ' Owner')),
                'username' => 'vendor_' . strtolower(Str::random(8)),
                'phone' => $cleanOwnerPhone ?? '+8801700000000',
                'password' => Hash::make($validated['owner_password'] ?? Str::random(24)),
                'role' => 'vendor',
                'status' => 'active',
                'is_active' => true,
            ]);

            if (!$request->expectsJson() && !$request->is('api/*')) {
                AuthController::clearTransientAuthSession($request);
                Auth::login($user);
                $request->session()->regenerate();
            }
        } elseif ($user->role === 'customer') {
            $user->update(['role' => 'vendor']);
        }

        $existingVendorProfile = VendorProfile::where('user_id', $user->id)->first();
        $logoUrl = MediaUploadService::fromRequest($request, 'logo', $existingVendorProfile?->logo_url, 1000, 84);
        $documentsPath = MediaUploadService::fromRequest($request, 'verification_document', $existingVendorProfile?->documents_path);

        $profile = VendorProfile::updateOrCreate(
            ['user_id' => $user->id],
            [
                'owner_name' => $user->name,
                'business_email' => $user->email,
                'phone' => $user->phone,
                'shop_name' => $validated['shop_name'],
                'brand_name' => $validated['shop_name'],
                'is_branched' => $isBranched,
                'business_license_no' => $validated['business_license_no'],
                'nid_number' => $cleanNid,
                'shop_address' => $vendorAddress,
                'gps_address' => $gpsAddress,
                'same_as_gps_location' => ($vendorAddress === $gpsAddress) && $sameAsGps,
                'city' => $city,
                'area' => $area,
                'shop_latitude' => $lat,
                'shop_longitude' => $lng,
                'categories' => $validated['categories'],
                'specialties' => $validated['categories'],
                'logo_url' => $logoUrl,
                'documents_path' => $documentsPath,
                'verification_status' => 'pending',
                'warranty_agreement_accepted' => true,
                'warranty_agreement_accepted_at' => $existingVendorProfile?->warranty_agreement_accepted_at ?? now(),
                'rejection_reason' => null,
                'rejected_at' => null,
                'rejection_visible_until' => null,
                'reviewed_by_admin_id' => null,
                'reviewed_at' => null,
                'commission_rate' => 10.00,
                'rating' => 0.00,
                'notify_sms_enabled' => $existingVendorProfile?->hasActiveSmsLeadSubscription()
                    ? (bool) $existingVendorProfile->notify_sms_enabled
                    : false,
                'notify_email_enabled' => true,
                'notify_in_app_enabled' => true,
                'sms_lead_subscription_expires_at' => $existingVendorProfile?->sms_lead_subscription_expires_at,
                'sms_lead_plan_code' => $existingVendorProfile?->sms_lead_plan_code,
            ]
        );

        if ($pkgOpt['provided']) {
            $profile->update([
                'provides_fixed_packages' => $pkgOpt['provides_fixed_packages'],
                'offered_package_ids' => $pkgOpt['package_ids'],
            ]);
        }

        $primaryShop = RepairShop::where('vendor_profile_id', $profile->id)->orderBy('id')->first();
        $baseSlug = Str::slug($validated['shop_name'] . ($branchName ? '-' . $branchName : ''));
        if ($baseSlug === '') {
            $baseSlug = 'vendor-shop-' . $profile->id;
        }

        if ($primaryShop) {
            $primaryShop->update([
                'name' => $validated['shop_name'],
                'is_branch' => $isBranched,
                'branch_name' => $branchName,
                'logo_url' => $logoUrl ?: $primaryShop->logo_url,
                'address' => $vendorAddress,
                'gps_address' => $gpsAddress,
                'same_as_gps_location' => ($vendorAddress === $gpsAddress) && $sameAsGps,
                'city' => $city,
                'area' => $area,
                'latitude' => $lat,
                'longitude' => $lng,
                'categories' => $serviceCategories,
                'supports_pickup' => $courierPickup,
                'supports_onsite_repair' => $inShopRepair,
                'specialties' => $validated['categories'],
                'inspection_fee' => $offersRepairs ? ($primaryShop->inspection_fee ?? 250) : 0,
                'base_labor_fee' => $offersRepairs ? ($primaryShop->base_labor_fee ?? 500) : 0,
                'is_active' => true,
                'is_public' => false,
                'setup_complete' => false,
                'accepts_direct_orders' => false,
            ]);
        } else {
            $slug = $baseSlug;
            if (RepairShop::where('slug', $slug)->exists()) {
                $slug .= '-' . $profile->id;
            }
            $primaryShop = RepairShop::create([
                'vendor_profile_id' => $profile->id,
                'name' => $validated['shop_name'],
                'slug' => $slug,
                'is_branch' => $isBranched,
                'branch_name' => $branchName,
                'logo_url' => $logoUrl,
                'description' => $offersRepairs
                    ? "Verified electronic repair workshop in {$area}, {$city}."
                    : "Verified spare parts store in {$area}, {$city}.",
                'address' => $vendorAddress,
                'gps_address' => $gpsAddress,
                'same_as_gps_location' => ($vendorAddress === $gpsAddress) && $sameAsGps,
                'city' => $city,
                'area' => $area,
                'latitude' => $lat,
                'longitude' => $lng,
                'rating' => 0.00,
                'review_count' => 0,
                'categories' => $serviceCategories,
                'supports_pickup' => $courierPickup,
                'supports_onsite_repair' => $inShopRepair,
                'specialties' => $validated['categories'],
                'inspection_fee' => $offersRepairs ? 250 : 0,
                'base_labor_fee' => $offersRepairs ? 500 : 0,
                'phone' => $user->phone ?? '+8801711000000',
                'is_active' => true,
                'is_public' => false,
                'setup_complete' => false,
                'accepts_direct_orders' => false,
            ]);
        }

        if ($pkgOpt['provided']) {
            $this->syncShopFixedPackages(
                $primaryShop,
                $pkgOpt['provides_fixed_packages'],
                $pkgOpt['package_ids']
            );
        }

        DB::table('shop_staff')->updateOrInsert(
            ['shop_id' => $primaryShop->id, 'user_id' => $user->id],
            [
                'role' => 'OWNER',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        app(\App\Services\NotificationHubService::class)->notifyAdmins(
            sourceKey: 'vendor_applications',
            type: 'VENDOR_APPLICATION',
            title: "New Vendor Application: {$profile->shop_name}",
            message: "{$profile->owner_name} ({$city}, {$area}) submitted workshop verification.",
            actionUrl: '/admin/vendors/pending'
        );

        if ($request->expectsJson() || $request->is('api/*')) {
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

        $availablePackages = $this->activePlatformPackages();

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
            $profile->user->update([
                'role' => 'vendor',
                'is_active' => true,
            ]);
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
                $this->syncShopFixedPackages($shop, true, array_map('intval', $profile->offered_package_ids));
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
                $profile->user->update(['role' => 'customer']);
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

        if (preg_match('/^data:([^;]+);base64,(.+)$/s', $raw, $matches)) {
            $mime = $matches[1];
            $binary = base64_decode($matches[2], true);
            if ($binary === false) {
                abort(422, 'Corrupted document data.');
            }

            return response($binary, 200)
                ->header('Content-Type', $mime)
                ->header('Content-Disposition', 'inline; filename="vendor-' . $profile->id . '-' . $type . '"');
        }

        if (!$this->isSafeAssetUrl($raw)) {
            abort(400, 'Invalid document URL.');
        }

        return redirect($raw);
    }

    private function isSafeAssetUrl(?string $url): bool
    {
        if (!$url) {
            return false;
        }
        $trimmed = trim($url);
        return str_starts_with($trimmed, 'https://')
            || str_starts_with($trimmed, 'http://')
            || (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//'))
            || str_starts_with($trimmed, 'data:image/');
    }

    private function activePlatformPackages(): Collection
    {
        if (!Schema::hasTable('service_packages')) {
            return collect();
        }

        return ServicePackage::where('is_active', true)
            ->orderBy('device_category')
            ->orderBy('fixed_price')
            ->orderBy('id')
            ->get();
    }

    /**
     * Normalize fixed-price platform package opt-in submitted from onboarding/setup forms.
     *
     * @return array{provided: bool, provides_fixed_packages: ?bool, package_ids: int[]}
     */
    private function normalizePackageOptIn(Request $request): array
    {
        if (!$request->has('provides_fixed_packages') && !$request->has('service_package_ids')) {
            return [
                'provided' => false,
                'provides_fixed_packages' => null,
                'package_ids' => [],
            ];
        }

        if ($request->has('provides_fixed_packages') && !$request->boolean('provides_fixed_packages')) {
            return [
                'provided' => true,
                'provides_fixed_packages' => false,
                'package_ids' => [],
            ];
        }

        $rawIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->input('service_package_ids', [])),
            fn (int $id) => $id > 0
        )));

        $validIds = (!empty($rawIds) && Schema::hasTable('service_packages'))
            ? ServicePackage::where('is_active', true)
                ->whereIn('id', $rawIds)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];

        if ($request->boolean('provides_fixed_packages') && empty($validIds)) {
            throw ValidationException::withMessages([
                'service_package_ids' => 'Please select at least one fixed-price repair package, or choose No.',
            ]);
        }

        return [
            'provided' => true,
            'provides_fixed_packages' => !empty($validIds),
            'package_ids' => $validIds,
        ];
    }

    /**
     * Synchronize a workshop's offered platform Fixed-Price Repair Packages.
     *
     * @param  int[]  $packageIds
     */
    private function syncShopFixedPackages(RepairShop $shop, ?bool $provides, array $packageIds): void
    {
        if ($provides === null || !Schema::hasTable('repair_shop_service_package')) {
            return;
        }

        if ($provides === false) {
            $shop->servicePackages()->sync([]);
            return;
        }

        $shop->servicePackages()->sync(array_values(array_unique(array_map('intval', $packageIds))));
    }
}
