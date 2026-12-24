<?php

namespace Tests\Feature;

use App\Models\DeliveryJob;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SparePartInstallationQuoteFlowTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkshopWithSparePart(array $shopOverrides = [], array $partOverrides = []): array
    {
        $vendorUser = User::factory()->create([
            'role' => 'vendor',
            'phone' => '017' . rand(10000000, 99999999),
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
        ]);

        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'shop_name' => $shopOverrides['name'] ?? 'Budget Fixer',
            'brand_name' => $shopOverrides['name'] ?? 'Budget Fixer',
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'shop_address' => 'Dhanmondi 27, Dhaka',
            'verification_status' => 'approved',
            'spare_parts' => true,
            'in_shop_repair' => true,
            'courier_pickup' => true,
        ]);

        $shop = RepairShop::create(array_merge([
            'vendor_profile_id' => $profile->id,
            'name' => 'Budget Fixer',
            'branch_name' => 'Dhanmondi',
            'slug' => 'budget-fixer-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'address' => 'Dhanmondi 27, Dhaka',
            'latitude' => 23.7465,
            'longitude' => 90.3760,
            'categories' => ['SPARE_PARTS', 'IN_SHOP_REPAIR', 'COURIER_PICKUP'],
            'rating' => 4.8,
            'review_count' => 18,
            'inspection_fee' => 0,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'is_active' => true,
            'is_public' => true,
        ], $shopOverrides));

        $part = SparePartListing::create(array_merge([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => '01av424-battery-thinkpad-t470-' . uniqid(),
            'product_group_key' => '01av424-battery-thinkpad-t470',
            'sku' => 'SP-T470-' . rand(100, 999),
            'title' => '01AV424 BATTERY FOR LENOVO THINKPAD T470',
            'part_category' => 'Laptop Battery',
            'brand' => 'Lenovo',
            'compatible_model' => 'ThinkPad T470',
            'condition_label' => 'Brand New',
            'image_url' => '/images/spare-parts/laptop-battery.webp',
            'has_specs' => false,
            'base_price' => 3250,
            'normal_price' => 3400,
            'offer_enabled' => true,
            'offer_price' => 3250,
            'assembly_fee' => null,
            'warranty_days' => 90,
            'stock_quantity' => 50,
            'wholesale_enabled' => true,
            'wholesale_min_qty' => 10,
            'wholesale_base_discount_pct' => 5,
            'wholesale_step_qty' => 10,
            'wholesale_step_discount_pct' => 2,
            'wholesale_max_discount_pct' => 15,
            'is_active' => true,
        ], $partOverrides));

        return [$vendorUser, $profile, $shop, $part];
    }

    /** @test */
    public function eligible_hardware_part_without_preset_fee_allows_installation_under_bulk_cap_while_tools_and_wholesalers_do_not(): void
    {
        [, $profile, $shop, $battery] = $this->createWorkshopWithSparePart();

        $this->assertTrue($battery->supportsWorkshopInstallation());
        $this->assertSame(3, $battery->maxInstallationQuantity());
        $pricing = $battery->resolveInstallationPricing($shop);
        $this->assertTrue($pricing['eligible']);
        $this->assertSame('QUOTE_REQUIRED', $pricing['mode']);
        $this->assertNull($pricing['fee_per_unit']);

        // Charger & Tool categories never allow installation
        $charger = SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => 'lenovo-usb-c-charger-' . uniqid(),
            'product_group_key' => 'lenovo-usb-c-charger',
            'sku' => 'SP-CHG-1',
            'title' => 'Lenovo 65W USB-C Power Adapter Charger',
            'part_category' => 'Adapter & Charger',
            'brand' => 'Lenovo',
            'base_price' => 1800,
            'normal_price' => 1800,
            'stock_quantity' => 20,
            'is_active' => true,
        ]);
        $this->assertFalse($charger->supportsWorkshopInstallation());

        // Wholesale-only shop never offers installation
        $wholesalerShop = RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => 'Bulk Parts Only Depot',
            'slug' => 'bulk-only-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Motijheel',
            'address' => 'Motijheel, Dhaka',
            'categories' => ['SPARE_PARTS'],
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'supports_pickup' => false,
            'supports_onsite_repair' => false,
            'is_active' => true,
            'is_public' => true,
        ]);
        $wholesalePart = SparePartListing::create([
            'shop_id' => $wholesalerShop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => 'wholesaler-screen-' . uniqid(),
            'product_group_key' => 'wholesaler-screen',
            'sku' => 'SP-WH-1',
            'title' => 'Galaxy A52 OLED Screen Assembly',
            'part_category' => 'Display & Touch',
            'brand' => 'Samsung',
            'base_price' => 4500,
            'normal_price' => 4500,
            'stock_quantity' => 30,
            'is_active' => true,
        ]);
        $this->assertFalse($wholesalePart->supportsWorkshopInstallation());

        // Customer toggling installation on bulk qty (> 3) is blocked with 422
        $customer = User::factory()->create(['role' => 'customer', 'city' => 'Dhaka', 'area' => 'Dhanmondi']);
        $this->actingAs($customer);

        $this->postJson('/cart/add', [
            'spare_part_id' => $battery->id,
            'quantity' => 5,
            'include_installation' => false,
        ])->assertStatus(200);

        $itemKey = 'sp_' . $battery->id;
        $this->patchJson("/cart/installation/{$itemKey}", [
            'include_installation' => true,
        ])->assertStatus(422);

        // Vendor buyer cannot request retail installation
        $otherVendor = User::factory()->create(['role' => 'vendor', 'city' => 'Dhaka']);
        $this->actingAs($otherVendor);
        $this->postJson('/cart/add', [
            'spare_part_id' => $battery->id,
            'quantity' => 1,
            'include_installation' => true,
        ])->assertStatus(422);
    }

    /** @test */
    public function vendor_preset_category_installation_rate_shows_extra_charge_in_checkout_order_summary_when_selected(): void
    {
        [$vendorUser, , $shop, $battery] = $this->createWorkshopWithSparePart();

        // Vendor saves a fixed installation fee for "Laptop Battery" in dashboard
        $this->actingAs($vendorUser)
            ->postJson('/vendor/spare-parts/installation-rates', [
                'shop_id' => $shop->id,
                'rates' => [
                    'Laptop Battery' => 450,
                ],
            ])
            ->assertStatus(200);

        $shop->refresh();
        $this->assertSame(450.0, $shop->getPartCategoryInstallationRate('Laptop Battery'));

        $customer = User::factory()->create([
            'role' => 'customer',
            'phone' => '01711112222',
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'address' => 'Road 5, Dhanmondi',
        ]);
        $this->actingAs($customer);

        // Customer adds 2 units WITHOUT installation initially
        $addResp = $this->postJson('/cart/add', [
            'spare_part_id' => $battery->id,
            'quantity' => 2,
            'include_installation' => false,
        ])->assertStatus(200);

        $itemKey = 'sp_' . $battery->id;
        $this->assertSame('FIXED', $addResp->json('item.installation_pricing_mode'));
        $this->assertSame(450, (int) $addResp->json('item.vendor_preset_install_fee'));
        $this->assertFalse($addResp->json('item.include_installation'));

        // Customer toggles installation ON right at Booking Checkout (/cart/checkout)
        $toggleResp = $this->patchJson("/cart/installation/{$itemKey}", [
            'include_installation' => true,
        ])->assertStatus(200);

        $this->assertTrue($toggleResp->json('item.include_installation'));
        $this->assertSame('FIXED', $toggleResp->json('item.installation_mode'));
        $this->assertSame(450.0, (float) $toggleResp->json('item.installation_fee_per_unit'));
        $this->assertSame(3250.0 + 450.0, (float) $toggleResp->json('item.price'));
        $this->assertSame(6500.0, (float) $toggleResp->json('breakdown.parts_only_subtotal'));
        $this->assertSame(900.0, (float) $toggleResp->json('breakdown.installation_subtotal'));

        // Booking Checkout displays Parts Price + Workshop Installation charge in Order Summary
        $checkoutHtml = $this->get('/cart/checkout')->assertStatus(200)->getContent();
        $this->assertStringContainsString('Workshop Installation', $checkoutHtml);
        $this->assertStringContainsString('Parts Price', $checkoutHtml);
        $this->assertStringContainsString('6,500.00', $checkoutHtml);
        $this->assertStringContainsString('+৳900.00', $checkoutHtml);
    }

    /** @test */
    public function unset_installation_price_requests_vendor_quote_notifies_customer_and_lets_customer_proceed_with_quote(): void
    {
        [$vendorUser, , $shop, $battery] = $this->createWorkshopWithSparePart();

        $customer = User::factory()->create([
            'role' => 'customer',
            'phone' => '01722223333',
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'address' => 'House 12, Road 8, Dhanmondi',
        ]);
        $this->actingAs($customer);

        // Add 2 units with installation (no preset fee -> QUOTE_REQUIRED)
        $this->postJson('/cart/add', [
            'spare_part_id' => $battery->id,
            'quantity' => 2,
            'include_installation' => true,
        ])->assertStatus(200);

        $checkoutHtml = $this->get('/cart/checkout')->assertStatus(200)->getContent();
        $this->assertStringContainsString('Quote requested', $checkoutHtml);

        // Confirm order with online payment -> defers gateway redirect until quote is resolved
        $placeResp = $this->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'SSLCOMMERZ',
            'phone' => '01722223333',
        ]);

        $orderReq = RepairRequest::latest('id')->firstOrFail();
        $placeResp->assertRedirect(route('requests.track', $orderReq->id));

        // Premature payment URL bounces back to tracker (and enforces customer auth)
        $this->actingAs($customer)->get("/checkout/payment/{$orderReq->id}")
            ->assertRedirect(route('requests.track', $orderReq->id));

        // Vendor cannot accept before quoting
        $this->actingAs($vendorUser);
        $this->post("/vendor/direct-orders/{$orderReq->id}/respond", [
            'decision' => 'accept',
        ])->assertSessionHas('error');

        // Vendor dashboard shows the per-qty quote prompt
        $dashHtml = $this->get('/vendor/dashboard?tab=direct_orders')->assertStatus(200)->getContent();
        $this->assertStringContainsString('Installation Quote Needed (2 qty)', $dashHtml);
        $this->assertStringContainsString('Send Quote', $dashHtml);

        // Vendor submits per-quantity quote: ৳500 / qty (2 × 500 = +৳1,000 total)
        $this->post("/vendor/direct-orders/{$orderReq->id}/installation-quote", [
            'quote_action' => 'quote',
            'fee_per_unit' => 500,
            'note' => 'Includes internal battery calibration.',
        ])->assertSessionHas('success');

        // Customer notification persisted
        $notif = UserNotification::where('user_id', $customer->id)
            ->where('type', 'INSTALLATION_QUOTE_UPDATED')
            ->latest('id')
            ->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString('500/unit', $notif->message);
        $this->assertSame('/requests/' . $orderReq->id . '/track', $notif->action_url);

        // Customer opens tracking page and sees both Proceed With Quote and Proceed Without Quote
        $this->actingAs($customer);
        $trackHtml = $this->get(route('requests.track', $orderReq->id))->assertStatus(200)->getContent();
        $this->assertStringContainsString('Order Update: Installation Quote Received', $trackHtml);
        $this->assertStringContainsString('Proceed With Quote', $trackHtml);
        $this->assertStringContainsString('Proceed Without Quote', $trackHtml);
        preg_match('/Proceed With Quote \(৳([0-9,]+\.\d{2})\)/', $trackHtml, $previewMatch);
        $this->assertNotEmpty($previewMatch[1] ?? null);
        $previewTotal = (float) str_replace(',', '', $previewMatch[1]);

        // Customer chooses Proceed With Quote
        $chooseResp = $this->post(route('requests.respond-installation-quote', $orderReq->id), [
            'decision' => 'with_quote',
        ]);
        $chooseResp->assertRedirect(route('payment.checkout', $orderReq->id));

        $orderReq->refresh();
        $orderReq->load(['repairJob', 'payments']);
        $this->assertSame(RepairRequest::STATUS_ASSIGNED, $orderReq->status);

        $pricing = \App\Services\OrderPricingEngine::forRepairRequest($orderReq);
        $this->assertSame(6500.0, (float) $pricing['parts_only_subtotal']);
        $this->assertSame(1000.0, (float) $pricing['installation_subtotal']);
        $this->assertSame(7500.0, (float) $pricing['items_subtotal']);
        $this->assertSame($previewTotal, (float) $pricing['total_payable']);
        $this->assertSame((float) $pricing['total_payable'], (float) $orderReq->quoted_final_amount);

        $txn = PaymentTransaction::where('repair_request_id', $orderReq->id)->firstOrFail();
        $this->assertSame((float) $pricing['total_payable'], (float) $txn->amount);

        $orderRow = Order::where('repair_request_id', $orderReq->id)->firstOrFail();
        $this->assertSame((float) $pricing['total_payable'], (float) $orderRow->total_amount);

        // Vendor receives notification that customer accepted the quote
        $vendorNotif = UserNotification::where('user_id', $vendorUser->id)
            ->where('type', 'INSTALLATION_QUOTE_ACCEPTED')
            ->latest('id')
            ->first();
        $this->assertNotNull($vendorNotif);
    }

    /** @test */
    public function customer_can_proceed_without_quote_after_vendor_quote_or_when_vendor_does_not_install(): void
    {
        [$vendorUser, , $shop, $battery] = $this->createWorkshopWithSparePart();

        $customer = User::factory()->create([
            'role' => 'customer',
            'phone' => '01733334444',
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'address' => 'House 9, Dhanmondi',
        ]);

        // Scenario A: Vendor quotes ৳600/unit; customer opts to proceed WITHOUT quote (part-only)
        $this->actingAs($customer);
        $this->postJson('/cart/add', [
            'spare_part_id' => $battery->id,
            'quantity' => 1,
            'include_installation' => true,
        ])->assertStatus(200);

        $this->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'phone' => '01733334444',
            'address' => 'House 9, Dhanmondi',
        ])->assertStatus(302);

        $orderA = RepairRequest::latest('id')->firstOrFail();
        $this->actingAs($vendorUser)
            ->post("/vendor/direct-orders/{$orderA->id}/installation-quote", [
                'quote_action' => 'quote',
                'fee_per_unit' => 600,
            ])
            ->assertStatus(302);

        $this->actingAs($customer)
            ->post(route('requests.respond-installation-quote', $orderA->id), [
                'decision' => 'without_quote',
            ])
            ->assertRedirect(route('requests.track', $orderA->id));

        $orderA->refresh();
        $this->assertSame(RepairRequest::STATUS_ASSIGNED, $orderA->status);
        $this->assertSame('NONE', $orderA->resolvedPickupMethod());
        $this->assertSame('COURIER', $orderA->resolvedReturnMethod());

        $pricingA = \App\Services\OrderPricingEngine::forRepairRequest($orderA);
        $this->assertSame(3250.0, (float) $pricingA['items_subtotal']);
        $this->assertSame(0.0, (float) $pricingA['installation_subtotal']);
        $this->assertSame(1, DeliveryJob::where('repair_request_id', $orderA->id)->where('direction', 'TO_CUSTOMER')->count());

        // Scenario B: Vendor declines installation ('unavailable'); customer notified & proceeds without installation
        $this->actingAs($customer);
        $this->postJson('/cart/add', [
            'spare_part_id' => $battery->id,
            'quantity' => 1,
            'include_installation' => true,
        ])->assertStatus(200);

        $this->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'phone' => '01733334444',
        ])->assertStatus(302);

        $orderB = RepairRequest::latest('id')->firstOrFail();
        $this->actingAs($vendorUser)
            ->post("/vendor/direct-orders/{$orderB->id}/installation-quote", [
                'quote_action' => 'unavailable',
                'note' => 'Bench slot full today.',
            ])
            ->assertStatus(302);

        $this->actingAs($customer);
        $trackHtmlB = $this->get(route('requests.track', $orderB->id))->assertStatus(200)->getContent();
        $this->assertStringContainsString('Order Update: Installation Not Available', $trackHtmlB);
        $this->assertStringContainsString('Proceed Without Installation', $trackHtmlB);

        $this->post(route('requests.respond-installation-quote', $orderB->id), [
            'decision' => 'without_quote',
        ])->assertRedirect(route('requests.track', $orderB->id));

        $orderB->refresh();
        $this->assertSame(RepairRequest::STATUS_ASSIGNED, $orderB->status);
        $this->assertSame('NONE', $orderB->resolvedPickupMethod());
        $this->assertSame('IN_SHOP', $orderB->resolvedReturnMethod());
        $pricingB = \App\Services\OrderPricingEngine::forRepairRequest($orderB);
        $this->assertSame(3250.0, (float) $pricingB['items_subtotal']);
        $this->assertSame(0.0, (float) $pricingB['logistics_total']);
    }
}
