<?php

namespace App\Services;

use App\Http\Controllers\AuthController;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\User;
use App\Models\VendorProfile;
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
 * Vendor Onboarding & Shop Setup Service (Week 4 Layered SoC + Week 8 Extract Class)
 * ============================================================================
 * Consolidates shared geo/dual-address normalization, fixed-price package opt-in,
 * capability/document validation, and atomic persistence for VendorOnboardingController
 * (`storeApply`, `store`, `completeSetupShop`).
 * ============================================================================
 */
class VendorOnboardingService
{
    private const NON_SERVICE_TAG_WORDS = [
        'laptop', 'phone', 'tablet', 'console', 'printer', 'smartwatch', 'student discount', 'pickup service',
    ];

    public function activePlatformPackages(): Collection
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
    public function normalizePackageOptIn(Request $request): array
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
    public function syncShopFixedPackages(RepairShop $shop, ?bool $provides, array $packageIds): void
    {
        if ($provides === null || !Schema::hasTable('repair_shop_service_package')) {
            return;
        }

        if ($provides === false) {
            $shop->servicePackages()->sync([]);
            \App\Http\Controllers\ServicePackageController::flushCatalogCache();
            return;
        }

        $shop->servicePackages()->sync(array_values(array_unique(array_map('intval', $packageIds))));
        \App\Http\Controllers\ServicePackageController::flushCatalogCache();
    }

    /**
     * Resolve BD coordinates -> city/area and normalize dual GPS + vendor shop addresses.
     *
     * @param  array<string, mixed>  $validated
     * @return array{lat: float, lng: float, city: string, area: string, gps_address: string, vendor_address: string, same_as_gps: bool}
     */
    public function resolveGeoAndDualAddresses(
        array $validated,
        bool $sameAsGps,
        float $defaultLat = 23.7937,
        float $defaultLng = 90.4066,
        bool $strictDualAddress = false,
        string $addressKey = 'shop_address',
        ?string $fallbackGpsAddress = null
    ): array {
        $latKey = array_key_exists('shop_latitude', $validated) ? 'shop_latitude' : 'latitude';
        $lngKey = array_key_exists('shop_longitude', $validated) ? 'shop_longitude' : 'longitude';

        $lat = isset($validated[$latKey]) && $validated[$latKey] !== '' ? (float) $validated[$latKey] : $defaultLat;
        $lng = isset($validated[$lngKey]) && $validated[$lngKey] !== '' ? (float) $validated[$lngKey] : $defaultLng;
        $resolvedGeo = BangladeshLocationResolver::resolve($lat, $lng);

        $city = !empty($validated['city'])
            ? BangladeshLocationResolver::normalizeCity($validated['city'])
            : $resolvedGeo['city'];
        $area = !empty($validated['area'])
            ? trim((string) $validated['area'])
            : $resolvedGeo['area'];

        $gpsAddress = trim((string) ($validated['gps_address'] ?? ''));
        $vendorAddress = trim((string) ($validated[$addressKey] ?? ''));

        if ($strictDualAddress) {
            if ($sameAsGps) {
                $effective = $gpsAddress !== '' ? $gpsAddress : $vendorAddress;
                if ($effective === '') {
                    throw ValidationException::withMessages([
                        'gps_address' => 'Please pin a GPS location on the map or provide a shop address.',
                    ]);
                }
                $gpsAddress = $effective;
                $vendorAddress = $effective;
            } else {
                if ($vendorAddress === '') {
                    throw ValidationException::withMessages([
                        $addressKey => 'Please enter your public vendor-provided shop address (or tick "Same as GPS location").',
                    ]);
                }
                if ($gpsAddress === '') {
                    $gpsAddress = $vendorAddress;
                }
            }
        } else {
            if ($gpsAddress === '') {
                $gpsAddress = $sameAsGps && $vendorAddress !== ''
                    ? $vendorAddress
                    : ($fallbackGpsAddress ?: "{$area}, {$city}");
            }
            if ($sameAsGps) {
                $vendorAddress = $gpsAddress;
            }
        }

        return [
            'lat' => $lat,
            'lng' => $lng,
            'city' => $city,
            'area' => $area,
            'gps_address' => $gpsAddress,
            'vendor_address' => $vendorAddress,
            'same_as_gps' => ($vendorAddress !== '' && $vendorAddress === $gpsAddress) && $sameAsGps,
        ];
    }

    /**
     * Normalize specialty tags & workshop capabilities (courier pickup, in-shop, spare parts).
     *
     * @param  array<string, mixed>  $validated
     * @param  array{provided: bool, provides_fixed_packages: ?bool, package_ids: int[]}  $pkgOpt
     * @return array{specialties: array<int, string>, courier_pickup: bool, in_shop_repair: bool, spare_parts: bool, has_fixed_packages: bool, service_categories: array<int, string>, offers_repairs: bool}
     */
    public function normalizeCapabilitiesAndSpecialties(
        Request $request,
        array $validated,
        array $pkgOpt,
        ?VendorProfile $existingProfile = null,
        bool $allowImplicitDefaults = false
    ): array {
        $rawSpecialties = $validated['specialties'] ?? ($validated['categories'] ?? []);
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

        $hasExplicit = $request->hasAny(['courier_pickup', 'in_shop_repair', 'spare_parts']);
        $courierPickup = ($allowImplicitDefaults && !$hasExplicit) ? true : $request->boolean('courier_pickup');
        $inShopRepair = ($allowImplicitDefaults && !$hasExplicit) ? true : $request->boolean('in_shop_repair');
        $spareParts = ($allowImplicitDefaults && !$hasExplicit) ? false : $request->boolean('spare_parts');

        $hasFixedPackages = $pkgOpt['provided']
            ? (bool) $pkgOpt['provides_fixed_packages']
            : (bool) ($existingProfile?->provides_fixed_packages ?? false);

        if ((!$allowImplicitDefaults || $hasExplicit) && !$courierPickup && !$inShopRepair && !$spareParts && !$hasFixedPackages) {
            throw ValidationException::withMessages([
                'services' => 'Please select at least one store capability: Courier pickup, In-shop repair, Spare parts wholesaler, or Fixed-price repair packages.',
            ]);
        }

        $serviceCategories = array_values(array_filter([
            $courierPickup ? 'COURIER_PICKUP' : null,
            $inShopRepair ? 'IN_SHOP_REPAIR' : null,
            $spareParts ? 'SPARE_PARTS' : null,
        ]));

        return [
            'specialties' => $specialties,
            'courier_pickup' => $courierPickup,
            'in_shop_repair' => $inShopRepair,
            'spare_parts' => $spareParts,
            'has_fixed_packages' => $hasFixedPackages,
            'service_categories' => $serviceCategories,
            'offers_repairs' => $courierPickup || $inShopRepair || $hasFixedPackages,
        ];
    }

    /**
     * Validate and resolve logo & verification document assets safely (SEC-02).
     *
     * @param  array<string, mixed>  $validated
     * @return array{logo_url: ?string, documents_path: ?string}
     */
    public function resolveApplicationMedia(Request $request, array $validated, ?VendorProfile $existingProfile): array
    {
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

        return [
            'logo_url' => $logoUrl,
            'documents_path' => $documentsPath,
        ];
    }

    /**
     * Persist dedicated vendor sign-up / edit application (`POST /vendor/apply`).
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $geo
     * @param  array<string, mixed>  $caps
     * @param  array<string, mixed>  $pkgOpt
     * @param  array{logo_url: ?string, documents_path: ?string}  $media
     */
    public function persistVendorApplication(
        Request $request,
        ?User $authUser,
        ?VendorProfile $existingProfile,
        bool $isEditMode,
        array $validated,
        string $email,
        string $cleanPhone,
        ?string $cleanNid,
        array $geo,
        array $caps,
        array $pkgOpt,
        array $media
    ): VendorProfile {
        $isBranched = $request->boolean('is_branched');
        $branchName = $isBranched
            ? (trim((string) ($validated['branch_name'] ?? '')) ?: "{$geo['area']} Main Branch")
            : null;

        if (!$isEditMode) {
            AuthController::clearTransientAuthSession($request);
        }

        return DB::transaction(function () use (
            $isEditMode, $authUser, $existingProfile, $validated, $email, $cleanPhone, $cleanNid,
            $geo, $isBranched, $branchName, $caps, $pkgOpt, $media
        ): VendorProfile {
            $vendorUser = $this->resolveOrCreateApplicationUser($isEditMode, $authUser, $existingProfile, $validated, $email, $cleanPhone);

            $profileData = [
                'owner_name' => trim((string) $validated['owner_name']),
                'business_email' => $email,
                'phone' => $cleanPhone,
                'shop_name' => trim((string) $validated['shop_name']),
                'brand_name' => trim((string) $validated['shop_name']),
                'is_branched' => $isBranched,
                'business_license_no' => !empty($validated['business_license_no']) ? trim((string) $validated['business_license_no']) : null,
                'nid_number' => $cleanNid,
                'shop_address' => $geo['vendor_address'] !== '' ? $geo['vendor_address'] : null,
                'gps_address' => $geo['gps_address'],
                'same_as_gps_location' => $geo['same_as_gps'],
                'city' => $geo['city'],
                'area' => $geo['area'],
                'shop_latitude' => $geo['lat'],
                'shop_longitude' => $geo['lng'],
                'categories' => $caps['specialties'],
                'specialties' => $caps['specialties'],
                'courier_pickup' => $caps['courier_pickup'],
                'in_shop_repair' => $caps['in_shop_repair'],
                'spare_parts' => $caps['spare_parts'],
                'notes' => !empty($validated['notes']) ? trim((string) $validated['notes']) : null,
                'logo_url' => $media['logo_url'],
                'documents_path' => $media['documents_path'],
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

            $savedProfile = VendorProfile::updateOrCreate(['user_id' => $vendorUser->id], $profileData);

            $primaryShop = RepairShop::where('vendor_profile_id', $savedProfile->id)->orderBy('id')->first();
            $baseSlug = Str::slug($validated['shop_name'] . ($branchName ? '-' . $branchName : '')) ?: ('vendor-shop-' . $savedProfile->id);

            $shopPayload = [
                'name' => trim((string) $validated['shop_name']),
                'is_branch' => $isBranched,
                'branch_name' => $branchName,
                'description' => !empty($validated['notes']) ? trim((string) $validated['notes']) : null,
                'logo_url' => $media['logo_url'],
                'address' => $geo['vendor_address'] !== '' ? $geo['vendor_address'] : null,
                'gps_address' => $geo['gps_address'],
                'same_as_gps_location' => $geo['same_as_gps'],
                'city' => $geo['city'],
                'area' => $geo['area'],
                'latitude' => $geo['lat'],
                'longitude' => $geo['lng'],
                'phone' => $cleanPhone,
                'email' => $email,
                'categories' => $caps['service_categories'],
                'specialties' => $caps['specialties'],
                'supports_pickup' => $caps['courier_pickup'],
                'supports_onsite_repair' => $caps['in_shop_repair'],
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
                $this->syncShopFixedPackages($primaryShop, $pkgOpt['provides_fixed_packages'], $pkgOpt['package_ids']);
            }

            $this->upsertOwnerStaffLink($primaryShop->id, $vendorUser->id);

            return $savedProfile;
        });
    }

    /**
     * Persist onboarding hub application (`POST /vendor/onboarding`).
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $geo
     * @param  array<string, mixed>  $caps
     * @param  array<string, mixed>  $pkgOpt
     */
    public function persistOnboardingSubmission(
        Request $request,
        array $validated,
        ?string $cleanOwnerPhone,
        string $cleanNid,
        array $geo,
        array $caps,
        array $pkgOpt
    ): VendorProfile {
        $isBranched = $request->boolean('is_branched');
        $branchName = $isBranched
            ? (trim((string) ($validated['branch_name'] ?? '')) ?: "{$geo['area']} Main Branch")
            : null;

        $user = $this->resolveOrCreateOnboardingUser($request, $validated, $cleanOwnerPhone);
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
                'shop_address' => $geo['vendor_address'],
                'gps_address' => $geo['gps_address'],
                'same_as_gps_location' => $geo['same_as_gps'],
                'city' => $geo['city'],
                'area' => $geo['area'],
                'shop_latitude' => $geo['lat'],
                'shop_longitude' => $geo['lng'],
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
            \App\Http\Controllers\ServicePackageController::flushCatalogCache();
        }

        $primaryShop = RepairShop::where('vendor_profile_id', $profile->id)->orderBy('id')->first();
        $baseSlug = Str::slug($validated['shop_name'] . ($branchName ? '-' . $branchName : '')) ?: ('vendor-shop-' . $profile->id);

        if ($primaryShop) {
            $primaryShop->update([
                'name' => $validated['shop_name'],
                'is_branch' => $isBranched,
                'branch_name' => $branchName,
                'logo_url' => $logoUrl ?: $primaryShop->logo_url,
                'address' => $geo['vendor_address'],
                'gps_address' => $geo['gps_address'],
                'same_as_gps_location' => $geo['same_as_gps'],
                'city' => $geo['city'],
                'area' => $geo['area'],
                'latitude' => $geo['lat'],
                'longitude' => $geo['lng'],
                'categories' => $caps['service_categories'],
                'supports_pickup' => $caps['courier_pickup'],
                'supports_onsite_repair' => $caps['in_shop_repair'],
                'specialties' => $validated['categories'],
                'inspection_fee' => $caps['offers_repairs'] ? ($primaryShop->inspection_fee ?? 250) : 0,
                'base_labor_fee' => $caps['offers_repairs'] ? ($primaryShop->base_labor_fee ?? 500) : 0,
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
                'description' => $caps['offers_repairs']
                    ? "Verified electronic repair workshop in {$geo['area']}, {$geo['city']}."
                    : "Verified spare parts store in {$geo['area']}, {$geo['city']}.",
                'address' => $geo['vendor_address'],
                'gps_address' => $geo['gps_address'],
                'same_as_gps_location' => $geo['same_as_gps'],
                'city' => $geo['city'],
                'area' => $geo['area'],
                'latitude' => $geo['lat'],
                'longitude' => $geo['lng'],
                'rating' => 0.00,
                'review_count' => 0,
                'categories' => $caps['service_categories'],
                'supports_pickup' => $caps['courier_pickup'],
                'supports_onsite_repair' => $caps['in_shop_repair'],
                'specialties' => $validated['categories'],
                'inspection_fee' => $caps['offers_repairs'] ? 250 : 0,
                'base_labor_fee' => $caps['offers_repairs'] ? 500 : 0,
                'phone' => $user->phone ?? '+8801711000000',
                'is_active' => true,
                'is_public' => false,
                'setup_complete' => false,
                'accepts_direct_orders' => false,
            ]);
        }

        if ($pkgOpt['provided']) {
            $this->syncShopFixedPackages($primaryShop, $pkgOpt['provides_fixed_packages'], $pkgOpt['package_ids']);
        }

        $this->upsertOwnerStaffLink($primaryShop->id, $user->id);

        return $profile;
    }

    /**
     * Parse pipe/parenthetical skill tags into deduplicated fixed-price ShopService entries.
     *
     * @param  array<int, string>  $skillTags
     * @return array<int, array{name: string, price: float|null, description: string|null}>
     */
    public function parseSkillTagServices(array $skillTags): array
    {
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
            if (!isset($parsedServices[$key])) {
                $parsedServices[$key] = ['name' => $svcName, 'price' => $svcPrice, 'description' => $svcDescription];
            }
        }

        return array_values($parsedServices);
    }

    /**
     * @param  array<int, string>  $onboardingTags
     * @param  array<int, array{name: string, price: float|null, description: string|null}>  $parsedServices
     * @return array<int, string>
     */
    public function mergeShopSpecialties(array $onboardingTags, array $parsedServices): array
    {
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
        return $shopSpecialties;
    }

    /**
     * Persist post-approval shop setup (`POST /vendor/setup-shop`).
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $geo
     * @param  array<string, mixed>  $caps
     * @param  array<string, mixed>  $pkgOpt
     */
    public function persistShopSetup(
        Request $request,
        User $user,
        VendorProfile $profile,
        ?RepairShop $primaryShop,
        bool $isEditingFirstShop,
        array $validated,
        string $cleanPhone,
        array $geo,
        array $caps,
        array $pkgOpt,
        float $inspectionFee,
        float $baseLaborFee,
        ?string $logoUrl,
        ?string $bannerUrl,
        array $parsedServices,
        array $shopSpecialties
    ): ?RepairShop {
        $shop = null;

        DB::transaction(function () use (
            $user, $profile, $primaryShop, $isEditingFirstShop, $request, $validated, $cleanPhone,
            $geo, $caps, $pkgOpt, $inspectionFee, $baseLaborFee, $logoUrl, $bannerUrl,
            $parsedServices, $shopSpecialties, &$shop
        ): void {
            $user->forceFill([
                'phone' => $cleanPhone,
                'status' => 'active',
                'is_active' => true,
            ])->save();

            if ($isEditingFirstShop) {
                $profile->update([
                    'shop_name' => trim((string) $validated['shop_name']),
                    'brand_name' => trim((string) $validated['shop_name']),
                    'phone' => $cleanPhone,
                    'shop_address' => $geo['vendor_address'],
                    'gps_address' => $geo['gps_address'],
                    'same_as_gps_location' => $geo['same_as_gps'],
                    'city' => $geo['city'],
                    'area' => $geo['area'],
                    'shop_latitude' => $geo['lat'],
                    'shop_longitude' => $geo['lng'],
                    'courier_pickup' => $caps['courier_pickup'],
                    'in_shop_repair' => $caps['in_shop_repair'],
                    'spare_parts' => $caps['spare_parts'],
                    'notes' => !empty($validated['description']) ? trim((string) $validated['description']) : $profile->notes,
                    'logo_url' => $logoUrl,
                ]);
            } else {
                $profile->update([
                    'courier_pickup' => $caps['courier_pickup'],
                    'in_shop_repair' => $caps['in_shop_repair'],
                    'spare_parts' => $caps['spare_parts'],
                ]);
            }

            $shopData = [
                'name' => trim((string) $validated['shop_name']),
                'description' => !empty($validated['description']) ? trim((string) $validated['description']) : ($caps['offers_repairs'] ? "Verified electronic repair workshop in {$geo['area']}, {$geo['city']}." : "Verified spare parts store in {$geo['area']}, {$geo['city']}."),
                'logo_url' => $logoUrl,
                'banner_url' => $bannerUrl,
                'phone' => $cleanPhone,
                'email' => $profile->business_email ?: $user->email,
                'address' => $geo['vendor_address'],
                'gps_address' => $geo['gps_address'],
                'same_as_gps_location' => $geo['same_as_gps'],
                'city' => $geo['city'],
                'area' => $geo['area'],
                'latitude' => $geo['lat'],
                'longitude' => $geo['lng'],
                'categories' => $caps['service_categories'],
                'specialties' => $shopSpecialties,
                'supports_pickup' => $caps['courier_pickup'],
                'supports_onsite_repair' => $caps['in_shop_repair'],
                'free_delivery' => $caps['courier_pickup'] ? ($primaryShop->free_delivery ?? false) : false,
                'inspection_fee' => $inspectionFee,
                'base_labor_fee' => $baseLaborFee,
                'pickup_fee' => $caps['courier_pickup'] && isset($validated['pickup_fee']) && $validated['pickup_fee'] !== '' ? (float) $validated['pickup_fee'] : null,
                'express_fee' => $caps['courier_pickup'] && isset($validated['express_fee']) && $validated['express_fee'] !== '' ? (float) $validated['express_fee'] : null,
                'is_active' => true,
                'is_public' => true,
                'setup_complete' => true,
                'accepts_direct_orders' => true,
            ];

            $defaultOffer = (!$caps['offers_repairs'] && $caps['spare_parts'])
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

            $this->syncShopServices($shop, $parsedServices, $caps['courier_pickup']);

            if ($pkgOpt['provided']) {
                $profile->update([
                    'provides_fixed_packages' => $pkgOpt['provides_fixed_packages'],
                    'offered_package_ids' => $pkgOpt['package_ids'],
                ]);
                $this->syncShopFixedPackages($shop, $pkgOpt['provides_fixed_packages'], $pkgOpt['package_ids']);
            }

            if ($request->boolean('sync_pricing_all_branches') && $profile->shops->count() > 1) {
                $this->syncPricingAcrossOtherBranches($profile, $shop, $validated, $caps, $pkgOpt, $inspectionFee, $baseLaborFee, $defaultOffer);
            }
        });

        return $shop;
    }

    public function isSafeRedirectDocumentUrl(?string $url): bool
    {
        if (!$url) {
            return false;
        }
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return false;
        }
        if (preg_match('/^https?:\/\/[^\s]+$/i', $trimmed)) {
            return true;
        }
        return str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//') && !str_contains($trimmed, '\\');
    }

    public function isSafeAssetUrl(?string $url): bool
    {
        if ($this->isSafeRedirectDocumentUrl($url)) {
            return true;
        }
        $trimmed = trim((string) $url);
        if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif|bmp|avif);base64,([A-Za-z0-9+\/=]+)$/i', $trimmed, $m)) {
            return base64_decode($m[2], true) !== false;
        }
        return false;
    }

    private function resolveOrCreateApplicationUser(
        bool $isEditMode,
        ?User $authUser,
        ?VendorProfile $existingProfile,
        array $validated,
        string $email,
        string $cleanPhone
    ): User {
        if ($isEditMode && $authUser && $existingProfile) {
            $authUser->update([
                'name' => trim((string) $validated['owner_name']),
                'email' => $email,
                'phone' => $cleanPhone,
            ]);
            return $authUser;
        }

        if (Auth::check()) {
            Auth::logout();
        }

        $baseUser = Str::slug(explode('@', $email)[0] ?: $validated['shop_name'], '_') ?: 'vendor';
        $username = $baseUser;
        $counter = 1;
        while (User::where('username', $username)->exists()) {
            $username = $baseUser . '_' . $counter++;
        }

        $vendorUser = (new User())->forceFill([
            'username' => $username,
            'name' => trim((string) $validated['owner_name']),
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
        $vendorUser->save();

        return $vendorUser;
    }

    private function resolveOrCreateOnboardingUser(Request $request, array $validated, ?string $cleanOwnerPhone): User
    {
        $user = $request->user();
        if (!$user) {
            $applicantEmail = !empty($validated['owner_email'])
                ? strtolower(trim((string) $validated['owner_email']))
                : ('vendor.' . Str::slug($validated['shop_name']) . '.' . strtolower(Str::random(4)) . '@meramot.applicant');

            if (User::whereRaw('LOWER(email) = ?', [$applicantEmail])->where('status', '!=', 'deleted')->exists()) {
                throw ValidationException::withMessages([
                    'owner_email' => 'An account with this email already exists. Sign in first before updating your vendor profile.',
                ]);
            }

            $user = (new User())->forceFill([
                'email' => $applicantEmail,
                'name' => trim((string) ($validated['owner_name'] ?? ($validated['shop_name'] . ' Owner'))),
                'username' => 'vendor_' . strtolower(Str::random(8)),
                'phone' => $cleanOwnerPhone ?? '+8801700000000',
                'password' => Hash::make($validated['owner_password'] ?? Str::random(24)),
                'role' => 'vendor',
                'status' => 'active',
                'is_active' => true,
            ]);
            $user->save();

            if (!$request->expectsJson() && !$request->is('api/*')) {
                AuthController::clearTransientAuthSession($request);
                Auth::login($user);
                $request->session()->regenerate();
            }

            return $user;
        }

        if ($user->role === 'customer') {
            $user->forceFill(['role' => 'vendor'])->save();
        }

        return $user;
    }

    private function upsertOwnerStaffLink(int $shopId, int $userId): void
    {
        DB::table('shop_staff')->updateOrInsert(
            ['shop_id' => $shopId, 'user_id' => $userId],
            [
                'role' => 'OWNER',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    /**
     * @param  array<int, array{name: string, price: float|null, description: string|null}>  $parsedServices
     */
    private function syncShopServices(RepairShop $shop, array $parsedServices, bool $courierPickup): void
    {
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
    }

    private function syncPricingAcrossOtherBranches(
        VendorProfile $profile,
        RepairShop $shop,
        array $validated,
        array $caps,
        array $pkgOpt,
        float $inspectionFee,
        float $baseLaborFee,
        string $defaultOffer
    ): void {
        $sharedRates = [
            'inspection_fee' => $inspectionFee,
            'base_labor_fee' => $baseLaborFee,
            'pickup_fee' => $caps['courier_pickup'] && isset($validated['pickup_fee']) && $validated['pickup_fee'] !== '' ? (float) $validated['pickup_fee'] : null,
            'express_fee' => $caps['courier_pickup'] && isset($validated['express_fee']) && $validated['express_fee'] !== '' ? (float) $validated['express_fee'] : null,
        ];
        foreach ($profile->shops()->where('id', '!=', $shop->id)->get() as $otherBranch) {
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
                $this->syncShopFixedPackages($otherBranch, $pkgOpt['provides_fixed_packages'], $pkgOpt['package_ids']);
            }
        }
    }
}
