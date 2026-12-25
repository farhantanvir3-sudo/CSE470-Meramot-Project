<?php

namespace App\Http\Controllers;

use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\VendorProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VendorServiceDealController extends Controller
{
    /**
     * Configure or clear promotional deal pricing on a Fixed-Price Repair Package
     * for a vendor branch (or across all vendor branches offering the package).
     *
     * Route: PUT /vendor/service-deals/packages/{package}
     */
    public function updatePackageDeal(Request $request, ServicePackage $package)
    {
        $resolved = $this->resolveAuthorizedVendorProfile($request);
        if (!$resolved instanceof VendorProfile) {
            return $resolved;
        }
        $vendorProfile = $resolved;
        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();

        $validated = $request->validate([
            'shop_id' => ['required', 'integer', function ($attr, $val, $fail) use ($ownedShopIds) {
                if (!in_array((int) $val, $ownedShopIds, true)) {
                    $fail('Selected shop branch does not belong to your vendor profile.');
                }
            }],
            'apply_all_branches' => 'nullable|boolean',
            'deal_enabled' => 'nullable|boolean',
            'deal_price' => 'nullable|numeric|min:1|max:500000',
            'deal_discount_pct' => 'nullable|numeric|min:0.5|max:90',
            'deal_starts_at' => 'nullable|date',
            'deal_ends_at' => 'nullable|date|after:deal_starts_at',
            'return_shop_id' => 'nullable|string|max:20',
        ]);

        $targetShopId = (int) $validated['shop_id'];
        $offersPackage = DB::table('repair_shop_service_package')
            ->where('repair_shop_id', $targetShopId)
            ->where('service_package_id', $package->id)
            ->exists();

        if (!$offersPackage) {
            return $this->failResponse($request, 'This workshop branch does not currently offer the selected fixed-price package.', 'shop_id');
        }

        $normalPrice = round((float) $package->fixed_price, 2);
        if ($normalPrice <= 1) {
            return $this->failResponse($request, 'Package fixed price must exceed ৳1 before setting a promotional deal.', 'deal_price');
        }

        $dealData = $this->resolveNormalizedDealPayload($request, $validated, $normalPrice);

        $targetShopIds = $request->boolean('apply_all_branches')
            ? DB::table('repair_shop_service_package')
                ->whereIn('repair_shop_id', $ownedShopIds)
                ->where('service_package_id', $package->id)
                ->pluck('repair_shop_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [$targetShopId];

        if (empty($targetShopIds)) {
            $targetShopIds = [$targetShopId];
        }

        $now = now();
        DB::table('repair_shop_service_package')
            ->whereIn('repair_shop_id', $targetShopIds)
            ->where('service_package_id', $package->id)
            ->update([
                'deal_enabled' => $dealData['deal_enabled'],
                'deal_price' => $dealData['deal_price'],
                'deal_discount_pct' => $dealData['deal_discount_pct'],
                'deal_starts_at' => $dealData['deal_starts_at'],
                'deal_ends_at' => $dealData['deal_ends_at'],
                'updated_at' => $now,
            ]);

        foreach (RepairShop::whereIn('id', $targetShopIds)->get() as $shop) {
            $shop->syncHasDealsFlag();
        }
        ServicePackageController::flushCatalogCache();

        $returnShopId = $this->resolveReturnShopId($request, $ownedShopIds, $targetShopId);
        $message = $dealData['deal_enabled']
            ? "Deal price updated for \"{$package->title}\" (৳" . number_format((float) $dealData['deal_price']) . ")."
            : "Promotional deal turned off for \"{$package->title}\".";

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => $message,
                'package_id' => $package->id,
                'shop_ids' => $targetShopIds,
                'deal' => $package->dealStateForShop(RepairShop::find($targetShopId)),
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'services_deals',
            'shop_id' => $returnShopId,
        ])->with('success', $message);
    }

    /**
     * Quick toggle to enable or disable an existing deal on a Fixed-Price Package pivot row.
     *
     * Route: POST /vendor/service-deals/packages/{package}/toggle
     */
    public function togglePackageDeal(Request $request, ServicePackage $package)
    {
        $resolved = $this->resolveAuthorizedVendorProfile($request);
        if (!$resolved instanceof VendorProfile) {
            return $resolved;
        }
        $vendorProfile = $resolved;
        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();

        $validated = $request->validate([
            'shop_id' => ['required', 'integer', function ($attr, $val, $fail) use ($ownedShopIds) {
                if (!in_array((int) $val, $ownedShopIds, true)) {
                    $fail('Selected shop branch does not belong to your vendor profile.');
                }
            }],
            'return_shop_id' => 'nullable|string|max:20',
        ]);

        $targetShopId = (int) $validated['shop_id'];
        $pivotRow = DB::table('repair_shop_service_package')
            ->where('repair_shop_id', $targetShopId)
            ->where('service_package_id', $package->id)
            ->first();

        if (!$pivotRow) {
            return $this->failResponse($request, 'This workshop branch does not offer the selected fixed-price package.', 'shop_id');
        }

        $nextEnabled = !((bool) $pivotRow->deal_enabled);
        if ($nextEnabled) {
            $state = ServicePackage::resolvePivotDealState((float) $package->fixed_price, (object) [
                'deal_enabled' => true,
                'deal_price' => $pivotRow->deal_price,
                'deal_discount_pct' => $pivotRow->deal_discount_pct,
                'deal_starts_at' => $pivotRow->deal_starts_at,
                'deal_ends_at' => $pivotRow->deal_ends_at,
            ]);

            if ($state['deal_price'] === null || $state['deal_price'] >= (float) $package->fixed_price) {
                return $this->failResponse($request, 'Set a valid deal price lower than the regular price first.', 'deal_price');
            }
        }

        DB::table('repair_shop_service_package')
            ->where('repair_shop_id', $targetShopId)
            ->where('service_package_id', $package->id)
            ->update([
                'deal_enabled' => $nextEnabled,
                'updated_at' => now(),
            ]);

        if ($shop = RepairShop::find($targetShopId)) {
            $shop->syncHasDealsFlag();
        }
        ServicePackageController::flushCatalogCache();

        $returnShopId = $this->resolveReturnShopId($request, $ownedShopIds, $targetShopId);
        $message = $nextEnabled
            ? "Deal reactivated for \"{$package->title}\"."
            : "Promotional deal paused for \"{$package->title}\".";

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => $message,
                'deal_enabled' => $nextEnabled,
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'services_deals',
            'shop_id' => $returnShopId,
        ])->with('success', $message);
    }

    /**
     * Configure or clear promotional deal pricing on a Workshop Fixed-Price Service (`ShopService`).
     *
     * Route: PUT /vendor/service-deals/services/{service}
     */
    public function updateShopServiceDeal(Request $request, ShopService $service)
    {
        $resolved = $this->resolveAuthorizedVendorProfile($request);
        if (!$resolved instanceof VendorProfile) {
            return $resolved;
        }
        $vendorProfile = $resolved;
        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();

        if (!in_array((int) $service->shop_id, $ownedShopIds, true)) {
            return $this->failResponse($request, 'This service does not belong to your vendor profile.', 'shop_id', 403);
        }

        $validated = $request->validate([
            'normal_price' => 'nullable|numeric|min:1|max:500000',
            'deal_enabled' => 'nullable|boolean',
            'deal_price' => 'nullable|numeric|min:1|max:500000',
            'deal_discount_pct' => 'nullable|numeric|min:0.5|max:90',
            'deal_starts_at' => 'nullable|date',
            'deal_ends_at' => 'nullable|date|after:deal_starts_at',
            'return_shop_id' => 'nullable|string|max:20',
        ]);

        $normalPrice = isset($validated['normal_price']) && (float) $validated['normal_price'] > 0
            ? round((float) $validated['normal_price'], 2)
            : $service->resolvedNormalPrice();

        if ($normalPrice <= 1) {
            return $this->failResponse($request, 'Set a regular fixed price above ৳1 before enabling a deal.', 'deal_price');
        }

        $dealData = $this->resolveNormalizedDealPayload($request, $validated, $normalPrice);

        $service->update([
            'base_price' => $normalPrice,
            'regular_price' => $dealData['deal_enabled'] ? $normalPrice : null,
            'deal_enabled' => $dealData['deal_enabled'],
            'deal_price' => $dealData['deal_price'],
            'deal_discount_pct' => $dealData['deal_discount_pct'] !== null
                ? max(1, min(95, (int) round((float) $dealData['deal_discount_pct'])))
                : null,
            'deal_starts_at' => $dealData['deal_starts_at'],
            'deal_ends_at' => $dealData['deal_ends_at'],
        ]);

        if ($shop = $service->shop) {
            $shop->syncHasDealsFlag();
        }

        $returnShopId = $this->resolveReturnShopId($request, $ownedShopIds, (int) $service->shop_id);
        $message = $dealData['deal_enabled']
            ? "Deal price updated for \"{$service->name}\" (৳" . number_format((float) $dealData['deal_price']) . ")."
            : "Promotional deal turned off for \"{$service->name}\".";

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => $message,
                'service_id' => $service->id,
                'deal' => $service->fresh()->dealState(),
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'services_deals',
            'shop_id' => $returnShopId,
        ])->with('success', $message);
    }

    /**
     * Quick toggle to enable or disable an existing deal on a Workshop Fixed-Price Service.
     *
     * Route: POST /vendor/service-deals/services/{service}/toggle
     */
    public function toggleShopServiceDeal(Request $request, ShopService $service)
    {
        $resolved = $this->resolveAuthorizedVendorProfile($request);
        if (!$resolved instanceof VendorProfile) {
            return $resolved;
        }
        $vendorProfile = $resolved;
        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();

        if (!in_array((int) $service->shop_id, $ownedShopIds, true)) {
            return $this->failResponse($request, 'This service does not belong to your vendor profile.', 'shop_id', 403);
        }

        $nextEnabled = !$service->deal_enabled;
        $normalPrice = $service->resolvedNormalPrice();

        if ($nextEnabled) {
            $probe = $service->replicate();
            $probe->deal_enabled = true;
            if (!$probe->isDealActive() && ($probe->deal_price === null || (float) $probe->deal_price >= $normalPrice)) {
                return $this->failResponse($request, 'Set a valid deal price lower than the regular price first.', 'deal_price');
            }
        }

        $service->update([
            'base_price' => $normalPrice,
            'regular_price' => $nextEnabled ? $normalPrice : null,
            'deal_enabled' => $nextEnabled,
        ]);

        if ($shop = $service->shop) {
            $shop->syncHasDealsFlag();
        }

        $returnShopId = $this->resolveReturnShopId($request, $ownedShopIds, (int) $service->shop_id);
        $message = $nextEnabled
            ? "Deal reactivated for \"{$service->name}\"."
            : "Promotional deal paused for \"{$service->name}\".";

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => $message,
                'deal_enabled' => $nextEnabled,
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'services_deals',
            'shop_id' => $returnShopId,
        ])->with('success', $message);
    }

    /**
     * Validate and normalize deal price, discount percentage, and optional start/end window.
     *
     * @return array{
     *   deal_enabled: bool,
     *   deal_price: ?float,
     *   deal_discount_pct: ?float,
     *   deal_starts_at: ?Carbon,
     *   deal_ends_at: ?Carbon
     * }
     */
    private function resolveNormalizedDealPayload(Request $request, array $validated, float $normalPrice): array
    {
        $dealEnabled = $request->boolean('deal_enabled');
        if (!$dealEnabled) {
            return [
                'deal_enabled' => false,
                'deal_price' => null,
                'deal_discount_pct' => null,
                'deal_starts_at' => null,
                'deal_ends_at' => null,
            ];
        }

        $rawDealPrice = isset($validated['deal_price']) && $validated['deal_price'] !== null && $validated['deal_price'] !== ''
            ? round((float) $validated['deal_price'], 2)
            : null;
        $rawDiscountPct = isset($validated['deal_discount_pct']) && $validated['deal_discount_pct'] !== null && $validated['deal_discount_pct'] !== ''
            ? round((float) $validated['deal_discount_pct'], 2)
            : null;

        if ($rawDealPrice === null && $rawDiscountPct === null) {
            throw ValidationException::withMessages([
                'deal_price' => ['Enter either a Deal Price in ৳ or a Discount %.'],
            ]);
        }

        if ($rawDealPrice !== null) {
            if ($rawDealPrice >= $normalPrice) {
                throw ValidationException::withMessages([
                    'deal_price' => ['Deal price must be strictly lower than the regular price (৳' . number_format($normalPrice, 2) . ').'],
                ]);
            }
            $dealPrice = $rawDealPrice;
            $dealDiscountPct = round((($normalPrice - $dealPrice) / $normalPrice) * 100, 2);
        } else {
            $dealDiscountPct = $rawDiscountPct;
            $dealPrice = round(max(1.0, $normalPrice * (1 - ($dealDiscountPct / 100))), 2);
            if ($dealPrice >= $normalPrice) {
                throw ValidationException::withMessages([
                    'deal_discount_pct' => ['Discount must reduce the deal price below the regular price.'],
                ]);
            }
        }

        $startsAt = !empty($validated['deal_starts_at'])
            ? Carbon::parse((string) $validated['deal_starts_at'])->startOfMinute()
            : null;

        $endsAt = null;
        if (!empty($validated['deal_ends_at'])) {
            $rawEnd = trim((string) $validated['deal_ends_at']);
            $parsedEnd = Carbon::parse($rawEnd);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawEnd)) {
                $parsedEnd = $parsedEnd->endOfDay();
            }
            if ($startsAt && $parsedEnd->lte($startsAt)) {
                throw ValidationException::withMessages([
                    'deal_ends_at' => ['End date must be after the start date.'],
                ]);
            }
            $endsAt = $parsedEnd;
        }

        return [
            'deal_enabled' => true,
            'deal_price' => $dealPrice,
            'deal_discount_pct' => $dealDiscountPct,
            'deal_starts_at' => $startsAt,
            'deal_ends_at' => $endsAt,
        ];
    }

    /**
     * Authorize authenticated approved vendor (or admin scoping a branch).
     */
    private function resolveAuthorizedVendorProfile(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            if ($request->expectsJson()) {
                return response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401);
            }
            return redirect()->route('login');
        }

        if ($user->role === 'vendor') {
            $owned = VendorProfile::where('user_id', $user->id)->first();
            if (!$owned) {
                if ($request->expectsJson()) {
                    return response()->json(['status' => 'error', 'message' => 'Vendor profile required.'], 403);
                }
                return redirect()->route('vendor.apply');
            }
            if ($owned->verification_status !== 'approved') {
                if ($request->expectsJson()) {
                    return response()->json(['status' => 'error', 'message' => 'Vendor approval required.'], 403);
                }
                return redirect()->route('vendor.onboarding');
            }
            return $owned;
        }

        if ($user->role === 'admin') {
            if ($request->filled('vendor_profile_id')) {
                $explicit = VendorProfile::find($request->input('vendor_profile_id'));
                if ($explicit) {
                    return $explicit;
                }
            }
            if ($request->filled('shop_id')) {
                $shop = RepairShop::find((int) $request->input('shop_id'));
                if ($shop && $shop->vendorProfile) {
                    return $shop->vendorProfile;
                }
            }
            return VendorProfile::orderBy('id')->firstOrFail();
        }

        if ($request->expectsJson()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized role.'], 403);
        }
        return redirect('/');
    }

    private function resolveReturnShopId(Request $request, array $ownedShopIds, int $fallbackShopId): string
    {
        $raw = trim((string) $request->input('return_shop_id', ''));
        if ($raw === 'all') {
            return 'all';
        }
        if ($raw !== '' && ctype_digit($raw) && in_array((int) $raw, $ownedShopIds, true)) {
            return $raw;
        }
        return (string) $fallbackShopId;
    }

    private function failResponse(Request $request, string $message, string $field = 'deal_price', int $status = 422)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => [$field => [$message]],
            ], $status);
        }

        if ($status === 403) {
            abort(403, $message);
        }

        return back()->withErrors([$field => $message])->withInput();
    }
}
