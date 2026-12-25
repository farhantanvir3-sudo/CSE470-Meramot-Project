<?php

namespace App\Http\Controllers;

use App\Models\RepairShop;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\CartManagementService;
use App\Services\DirectOrderPlacementService;
use App\Services\MarketplacePricingService;
use App\Services\VoucherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * ============================================================================
 * FEATURE R8: Direct Service Package Catalog & Unified Direct-Order Cart Flow
 * ============================================================================
 * Refactored per CSE470 Week 4 (MVC / Layered SoC) & Week 8 (Extract Class):
 * Thin controller delegating cart/location/quick-match logic to CartManagementService
 * and atomic direct order placement to DirectOrderPlacementService.
 * ============================================================================
 */
class ServicePackageController extends Controller
{
    public const REGULAR_DELIVERY_FEE = 80;
    public const EXPRESS_DELIVERY_FEE = 150;
    public const SERVICE_CHARGE_RATE = 0.05;
    public const MIN_SERVICE_CHARGE = 30;
    public const MAX_QUICKMATCH_RADIUS_KM = 20.0;
    public const PROXIMITY_BAND_KM = 1.0;

    public function __construct(
        private readonly CartManagementService $cartService,
        private readonly DirectOrderPlacementService $orderService
    ) {
    }

    public static function flushCatalogCache(): void
    {
        Cache::forget('meramot.packages.active_all');
        Cache::forget('meramot.packages.categories');
        Cache::forget('meramot.packages.strict_capability');
        Cache::forever('meramot.pkg_catalog.ver', (string) microtime(true));
        ShopDiscoveryController::flushHomeCache();
    }

    public static function resolveCommissionRatePct(?RepairShop $shop = null, array $customerLocation = [], array $cart = []): float
    {
        if (empty($customerLocation) && empty($cart)) {
            return $shop
                ? $shop->effectiveCommissionRatePct()
                : VendorProfile::DEFAULT_COMMISSION_RATE;
        }

        return MarketplacePricingService::resolveOrderFeeRatePct($shop, $customerLocation, [
            'cart' => $cart,
        ]);
    }

    public static function calculateServiceCharge(float $subtotal, ?RepairShop $shop = null, array $customerLocation = [], array $cart = []): float
    {
        if ($subtotal <= 0) {
            return 0.0;
        }
        $ratePct = self::resolveCommissionRatePct($shop, $customerLocation, $cart);
        return round($subtotal * ($ratePct / 100.0), 2);
    }

    public static function evaluateVoucher(
        ?string $rawCode,
        float $subtotal,
        float $deliveryFee = 80.0,
        ?RepairShop $shop = null,
        ?User $user = null,
        ?float $activeFeeRatePct = null,
        ?string $paymentMethod = null,
        bool $isCourierFulfillment = true,
        bool $enforcePaymentMethod = false,
        ?int $currentRepairRequestId = null
    ): array {
        return app(VoucherService::class)->evaluate(
            $rawCode,
            $subtotal,
            $deliveryFee,
            $shop,
            $user,
            $activeFeeRatePct,
            $paymentMethod,
            $isCourierFulfillment,
            $enforcePaymentMethod,
            $currentRepairRequestId
        );
    }

    /**
     * @param  int[]  $packageIds
     */
    public function quickMatchWorkshop(array $customerLocation, array $packageIds = []): ?RepairShop
    {
        return $this->cartService->quickMatchWorkshop($customerLocation, $packageIds);
    }

    /**
     * Apply a single voucher to the active cart session (replaces any prior voucher).
     * Route: POST /cart/voucher/apply
     */
    public function applyVoucher(Request $request)
    {
        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartService->cartHasSpareParts($cart))) {
            return $resp;
        }

        $validated = $request->validate([
            'voucher_code' => 'required|string|max:40',
            'fulfillment_mode' => 'nullable|in:COURIER_PICKUP,IN_SHOP',
            'pickup_method' => 'nullable|in:NONE,IN_SHOP,COURIER',
            'return_method' => 'nullable|in:IN_SHOP,COURIER',
            'delivery_type' => 'nullable|in:REGULAR,EXPRESS',
            'payment_method' => 'nullable|string|max:24',
        ]);

        $res = $this->cartService->applyVoucher($request, $validated);
        if (!$res['ok']) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $res['message']], 422)
                : back()->with('error', $res['message']);
        }

        $eval = $res['eval'];
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'voucher_code' => $eval['code'],
                'discount' => $eval['discount'],
                'discount_type' => $eval['discount_type'],
                'discount_value' => $eval['discount_value'],
                'max_discount_amount' => $eval['max_discount_amount'],
                'min_order_amount' => $eval['min_order_amount'],
                'required_payment_method' => $eval['required_payment_method'],
                'label' => $eval['label'],
            ]);
        }

        return back()->with('success', "Voucher {$eval['code']} applied — {$eval['label']} (-৳" . number_format($eval['discount'], 0) . ').');
    }

    /**
     * Remove active promotional voucher from cart session.
     * Route: DELETE /cart/voucher
     */
    public function removeVoucher(Request $request)
    {
        session()->forget('cart_voucher_code');
        return $request->expectsJson()
            ? response()->json(['success' => true])
            : back()->with('success', 'Promo voucher removed.');
    }

    /**
     * Persist navbar / browser map location into session and refresh auto-matched workshop.
     * Route: POST /location/sync
     */
    public function syncCustomerLocation(Request $request)
    {
        $validated = $request->validate([
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'address' => 'nullable|string|max:500',
        ]);

        return response()->json($this->cartService->syncCustomerLocation($request, $validated));
    }

    /**
     * Display service package catalog with Smart Quick-Match & local shop selector.
     * Route: GET /packages/catalog
     */
    public function index(Request $request)
    {
        return view('packages.catalog', $this->cartService->buildCatalogViewData($request));
    }

    /**
     * Add a Spare Part (`spare_part_id`), Fixed Package (`package_id`), or Shop Service (`service_name` + `shop_id`) to Cart.
     * Route: POST /cart/add
     */
    public function addToCart(Request $request)
    {
        $isSparePartAdd = $request->filled('spare_part_id');
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartAdd)) {
            return $resp;
        }

        $res = $isSparePartAdd
            ? $this->handleSparePartAdd($request)
            : $this->handleServiceOrPackageAdd($request);

        if (!$res['ok']) {
            return $this->respondCartError($request, $res);
        }

        if (!$request->expectsJson()) {
            return $request->boolean('buy_now')
                ? redirect()->route('cart.checkout')->with('success', $res['message'])
                : redirect()->route('cart.view')->with('success', $res['message']);
        }

        $payload = [
            'success' => true,
            'message' => $res['message'],
            'cart_count' => $res['cart_count'],
            'shop_id' => $res['shop_id'],
            'shop_name' => $res['shop_name'],
        ];
        if (isset($res['item'])) {
            $payload['item'] = $res['item'];
        }

        return response()->json($payload);
    }

    /**
     * Switch target shop for Direct-Order Cart (enforces same-city boundary when customer city is set).
     * Route: POST /cart/shop
     */
    public function selectCartShop(Request $request)
    {
        if ($resp = $this->guardCustomerOrdering($request)) {
            return $resp;
        }

        $validated = $request->validate(['shop_id' => 'required|exists:repair_shops,id']);
        $res = $this->cartService->selectCartShop($request, (int) $validated['shop_id']);

        return $res['ok']
            ? redirect()->route('cart.view')->with('success', $res['success'])
            : redirect()->route('cart.view')->with('warning', $res['warning']);
    }

    /**
     * View single-page Direct-Order Cart Wizard.
     * Route: GET /cart
     */
    public function viewCart(Request $request)
    {
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartService->cartHasSpareParts($cart);
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart || empty($cart))) {
            return $resp;
        }

        return view('packages.cart', $this->cartService->buildCartOrCheckoutViewData($request, true));
    }

    /**
     * Remove item from cart.
     * Route: DELETE /cart/remove/{packageId}
     */
    public function removeFromCart(Request $request, $packageId)
    {
        $packageId = rawurldecode((string) $packageId);
        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartService->cartHasSpareParts($cart))) {
            return $resp;
        }

        $result = $this->cartService->removeFromCart($request, $packageId);
        if (!$request->expectsJson()) {
            return redirect()->route('cart.view')->with('success', 'Service removed from cart.');
        }

        return response()->json($result);
    }

    /**
     * Update cart item quantity.
     * Route: PATCH /cart/update/{packageId}
     */
    public function updateCartQuantity(Request $request, $packageId)
    {
        $packageId = rawurldecode((string) $packageId);
        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartService->cartHasSpareParts($cart))) {
            return $resp;
        }

        $result = $this->cartService->updateCartQuantity($request, $packageId);
        if (!$result['ok']) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $result['message'], 'errors' => ['quantity' => [$result['message']]]], 422)
                : redirect()->route('cart.view')->with('error', $result['message'])->withErrors(['quantity' => $result['message']]);
        }

        if (!$request->expectsJson()) {
            return redirect()->route('cart.view')->with('success', 'Cart quantity updated.');
        }

        unset($result['ok']);
        return response()->json($result);
    }

    /**
     * Toggle optional workshop installation on an eligible non-bulk spare-part item in Cart or Checkout.
     * Route: PATCH /cart/installation/{packageId}
     */
    public function toggleCartInstallation(Request $request, $packageId)
    {
        $packageId = rawurldecode((string) $packageId);
        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartService->cartHasSpareParts($cart))) {
            return $resp;
        }

        $result = $this->cartService->toggleCartInstallation($request, $packageId);
        if (!$result['ok']) {
            return $this->respondCartError($request, $result);
        }

        if (!$request->expectsJson()) {
            return back()->with('success', $result['wants_install'] ? 'Workshop installation enabled.' : 'Workshop installation removed.');
        }

        return response()->json([
            'success' => true,
            'message' => $result['wants_install'] ? 'Workshop installation updated.' : 'Switched to parts only.',
            'item' => $result['item'],
            'breakdown' => $result['breakdown'],
        ]);
    }

    /**
     * Clear entire cart.
     * Route: POST /cart/clear
     */
    public function clearCart(Request $request)
    {
        $wasSparePartCart = $this->cartService->cartHasSpareParts(session()->get('cart', []));
        if ($resp = $this->guardCustomerOrdering($request, $wasSparePartCart)) {
            return $resp;
        }

        session()->forget(['cart', 'cart_shop_id', 'cart_shop_locked', 'cart_shop_manual', 'cart_voucher_code']);
        $this->cartService->syncDatabaseCart($request->user(), null, []);

        return $wasSparePartCart
            ? redirect()->route('spare-parts.index')->with('success', 'Your spare parts cart has been cleared.')
            : redirect()->route('packages.catalog')->with('success', 'Your cart has been cleared.');
    }

    /**
     * Proceed to checkout screen.
     * Route: GET /cart/checkout
     */
    public function checkout(Request $request)
    {
        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartService->cartHasSpareParts($cart))) {
            return $resp;
        }

        if (empty($cart)) {
            return redirect()->route('packages.catalog')->with('error', 'Your cart is empty');
        }

        return view('packages.checkout', $this->cartService->buildCartOrCheckoutViewData($request, false));
    }

    /**
     * Place Direct Order from Cart (Unified Direct-Order Architecture in Laravel MVC).
     * Route: POST /cart/checkout/place
     */
    public function placeDirectOrder(Request $request)
    {
        if (!$request->user()) {
            return $this->redirectUnauthenticatedDirectOrder($request);
        }

        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartService->cartHasSpareParts($cart))) {
            return $resp;
        }

        if (empty($cart)) {
            return redirect()->route('packages.catalog')->with('error', 'Your cart is empty');
        }

        $validated = $request->validate([
            'shop_id' => 'nullable|exists:repair_shops,id',
            'fulfillment_mode' => 'nullable|in:COURIER_PICKUP,IN_SHOP',
            'pickup_method' => 'nullable|in:NONE,IN_SHOP,COURIER',
            'return_method' => 'nullable|in:IN_SHOP,COURIER',
            'schedule_type' => 'required|in:NOW,LATER',
            'scheduled_at' => 'nullable|date',
            'delivery_type' => 'nullable|in:REGULAR,EXPRESS',
            'payment_method' => 'required|in:CASH,SSLCOMMERZ,BKASH,NAGAD,CARD',
            'voucher_code' => 'nullable|string|max:40',
            'area' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'phone' => 'required|string|max:30',
            'problem_note' => 'nullable|string|max:1000',
        ]);

        $res = $this->orderService->placeOrder($request->user(), $validated, $request);
        if (!$res['ok']) {
            return back()->with('error', $res['message']);
        }

        $repairRequest = $res['repair_request'];
        $shop = $res['shop'];
        $orderNoun = $res['is_pure_spare_part'] ? 'Order' : 'Booking';

        if ($res['has_pending_install_quote']) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('success', "Order #{$repairRequest->id} sent to {$shop->name}. Waiting for workshop installation quote — we will notify you once updated.");
        }

        if ($res['payment_method'] !== 'CASH') {
            session()->flash('preselected_payment_method', $res['payment_method']);
            return redirect("/checkout/payment/{$repairRequest->id}")
                ->with('success', "{$orderNoun} #{$repairRequest->id} created with {$shop->name}. Complete checkout below.");
        }

        return redirect()
            ->route('requests.track', $repairRequest->id)
            ->with('success', "{$orderNoun} #{$repairRequest->id} sent to {$shop->name} and awaiting confirmation.");
    }

    private function handleServiceOrPackageAdd(Request $request): array
    {
        $validated = $request->validate([
            'package_id' => 'nullable|exists:service_packages,id',
            'shop_id' => 'nullable|exists:repair_shops,id',
            'service_name' => 'required_without:package_id|nullable|string|max:255',
            'description' => 'nullable|string|max:500',
            'price' => 'required_without:package_id|nullable|numeric|min:0',
            'quantity' => 'nullable|integer|min:1|max:10',
            'customer_lat' => 'nullable|numeric|between:-90,90',
            'customer_lng' => 'nullable|numeric|between:-180,180',
            'customer_city' => 'nullable|string|max:100',
            'customer_area' => 'nullable|string|max:120',
        ]);

        return $this->cartService->addServiceOrPackageToCart($request, $validated);
    }

    private function handleSparePartAdd(Request $request): array
    {
        $validated = $request->validate([
            'spare_part_id' => 'required|integer|exists:spare_part_listings,id',
            'spec_code' => 'nullable|string|max:100',
            'quantity' => 'nullable|integer|min:1|max:10000',
            'include_installation' => 'nullable|boolean',
            'buy_now' => 'nullable|boolean',
            'customer_lat' => 'nullable|numeric|between:-90,90',
            'customer_lng' => 'nullable|numeric|between:-180,180',
            'customer_city' => 'nullable|string|max:100',
            'customer_area' => 'nullable|string|max:120',
        ]);

        return $this->cartService->addSparePartToCart($request, $validated);
    }

    private function respondCartError(Request $request, array $res)
    {
        $status = (int) ($res['status'] ?? 422);
        $msg = (string) $res['message'];
        $errKey = $res['error_key'] ?? null;

        if ($request->expectsJson()) {
            $body = ['success' => false, 'message' => $msg];
            if ($errKey && $errKey !== 'cart') {
                $body['errors'] = [$errKey => [$msg]];
            }
            return response()->json($body, $status);
        }

        if (!empty($res['flash_error']) && $errKey) {
            $redir = back()->with('error', $res['flash_error'])->withErrors([$errKey => $msg]);
            return !empty($res['with_input']) ? $redir->withInput() : $redir;
        }
        if (!empty($res['flash_error'])) {
            return back()->with('error', $res['flash_error']);
        }
        if ($errKey) {
            $redir = back()->withErrors([$errKey => $msg]);
            return !empty($res['with_input']) ? $redir->withInput() : $redir;
        }

        return back()->with('error', $msg);
    }

    private function redirectUnauthenticatedDirectOrder(Request $request)
    {
        $refererPath = (string) (parse_url((string) $request->headers->get('referer', ''), PHP_URL_PATH) ?? '');
        $intendedPath = str_starts_with($refererPath, '/cart/checkout')
            ? route('cart.checkout', [], false)
            : route('cart.view', [], false);
        $request->session()->put('url.intended', $intendedPath);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'You need to sign in first to confirm your order.',
                'login_url' => route('login', ['intended' => $intendedPath]),
            ], 401);
        }

        return redirect()
            ->route('login', ['intended' => $intendedPath])
            ->with('warning', 'You need to sign in first to confirm your order.');
    }

    private function guardCustomerOrdering(Request $request, bool $allowVendorSpareParts = false)
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }

        if ($user->role === 'vendor' && $allowVendorSpareParts) {
            if ($user->isBanned()) {
                $msg = 'Account Restricted: Your account is restricted from placing new orders.';
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 403)
                    : redirect('/vendor/dashboard')->with('error', $msg);
            }
            return null;
        }

        if ($user->role !== 'customer') {
            $vendorMsg = $user->role === 'vendor'
                ? 'Vendor accounts can purchase spare parts from other workshops, but cannot book customer repair services.'
                : 'Only customer accounts can order repair services.';

            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $vendorMsg], 403);
            }

            return match ($user->role) {
                'admin' => redirect('/admin')->with('warning', 'Only customer accounts can place service orders.'),
                'vendor' => redirect('/vendor/dashboard')->with('warning', $vendorMsg),
                'delivery_agent', 'delivery' => redirect('/delivery')->with('warning', 'Only customer accounts can place service orders.'),
                default => redirect('/'),
            };
        }

        if ($user->isBanned()) {
            $msg = 'Account Restricted: Your account is restricted from placing new service orders. You may continue to view your ongoing and past orders.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 403)
                : redirect('/requests')->with('error', $msg);
        }

        return null;
    }
}
