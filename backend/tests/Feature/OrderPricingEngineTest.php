<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentGatewayController;
use App\Http\Controllers\VendorBranchController;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use App\Models\Voucher;
use App\Services\OrderPricingEngine;
use App\Services\PdfInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPricingEngineTest extends TestCase
{
    use RefreshDatabase;

    private function createVendorAndShop(array $shopOverrides = [], array $profileOverrides = []): array
    {
        $vendor = User::factory()->create([
            'role' => 'vendor',
            'is_active' => true,
            'city' => $shopOverrides['city'] ?? 'Dhaka',
            'area' => $shopOverrides['area'] ?? 'Banani',
            'phone' => '017' . rand(10000000, 99999999),
        ]);

        $profile = VendorProfile::create(array_merge([
            'user_id' => $vendor->id,
            'shop_name' => $shopOverrides['name'] ?? 'Engine Test Workshop',
            'owner_name' => $vendor->name,
            'business_email' => $vendor->email,
            'phone' => $vendor->phone,
            'business_license_no' => 'TRAD/DNCC/' . rand(100000, 999999),
            'nid_number' => '1994' . rand(100000000, 999999999),
            'verification_status' => 'approved',
            'shop_address' => 'Road 11, Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'spare_parts' => true,
            'provides_fixed_packages' => true,
            'commission_rate' => 8.00,
        ], $profileOverrides));

        $shop = RepairShop::factory()->create(array_merge([
            'vendor_profile_id' => $profile->id,
            'name' => 'Engine Test Workshop ' . rand(10, 99),
            'slug' => 'engine-shop-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'SPARE_PARTS'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'is_active' => true,
            'is_public' => true,
        ], $shopOverrides));

        return [$vendor, $profile, $shop];
    }

    /** @test */
    public function all_four_repair_handover_leg_combinations_price_accurately_and_create_exact_delivery_jobs(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true, 'city' => 'Dhaka', 'area' => 'Banani']);
        [$vendor, , $shop] = $this->createVendorAndShop(['area' => 'Gulshan']);
        $pkg = ServicePackage::factory()->create(['title' => 'Board Diagnostic & Tuning', 'fixed_price' => 1000]);
        $shop->servicePackages()->syncWithoutDetaching([$pkg->id]);

        $cases = [
            ['pickup' => 'IN_SHOP', 'return' => 'IN_SHOP', 'tier' => 'REGULAR', 'expectedLogistics' => 0.0, 'expectToShop' => false, 'expectToCust' => false],
            ['pickup' => 'IN_SHOP', 'return' => 'COURIER', 'tier' => 'REGULAR', 'expectedLogistics' => 40.0, 'expectToShop' => false, 'expectToCust' => true],
            ['pickup' => 'IN_SHOP', 'return' => 'COURIER', 'tier' => 'EXPRESS', 'expectedLogistics' => 75.0, 'expectToShop' => false, 'expectToCust' => true],
            ['pickup' => 'COURIER', 'return' => 'IN_SHOP', 'tier' => 'REGULAR', 'expectedLogistics' => 40.0, 'expectToShop' => true, 'expectToCust' => false],
            ['pickup' => 'COURIER', 'return' => 'COURIER', 'tier' => 'REGULAR', 'expectedLogistics' => 80.0, 'expectToShop' => true, 'expectToCust' => true],
            ['pickup' => 'COURIER', 'return' => 'COURIER', 'tier' => 'EXPRESS', 'expectedLogistics' => 150.0, 'expectToShop' => true, 'expectToCust' => true],
        ];

        foreach ($cases as $c) {
            $this->actingAs($customer)->postJson('/cart/add', [
                'package_id' => $pkg->id,
                'shop_id' => $shop->id,
                'quantity' => 1,
            ])->assertOk();

            $needsAddr = $c['pickup'] === 'COURIER' || $c['return'] === 'COURIER';
            $payload = [
                'shop_id' => $shop->id,
                'pickup_method' => $c['pickup'],
                'return_method' => $c['return'],
                'schedule_type' => 'NOW',
                'delivery_type' => $c['tier'],
                'payment_method' => 'CASH',
                'phone' => '01711223344',
                'area' => 'Banani',
            ];
            if ($needsAddr) {
                $payload['address'] = 'House 12, Road 11, Banani, Dhaka';
            }

            $this->actingAs($customer)->post('/cart/checkout/place', $payload)->assertRedirect();

            $req = RepairRequest::latest('id')->firstOrFail();
            $pricing = OrderPricingEngine::forRepairRequest($req);

            $this->assertEquals(1000.0, $pricing['items_subtotal']);
            $this->assertEquals($c['expectedLogistics'], $pricing['logistics_total']);
            $this->assertEquals(80.0, $pricing['platform_fee']);
            $this->assertEquals(round(1080.0 + $c['expectedLogistics'], 2), $pricing['subtotal_amount']);
            $this->assertEquals(round(1080.0 + $c['expectedLogistics'], 2), $pricing['total_payable']);

            $order = Order::where('repair_request_id', $req->id)->firstOrFail();
            $this->assertEquals($c['pickup'], $order->pickup_method);
            $this->assertEquals($c['return'], $order->return_method);
            $this->assertEquals($c['expectedLogistics'], (float) $order->logistics_total);
            $this->assertEquals(1000.0, (float) $order->items_subtotal);

            $this->actingAs($vendor)->post("/vendor/direct-orders/{$req->id}/respond", ['decision' => 'accept'])->assertRedirect();

            $hasToShop = DeliveryJob::where('repair_request_id', $req->id)->where('direction', 'TO_SHOP')->exists();
            $this->assertSame($c['expectToShop'], $hasToShop);

            $job = RepairJob::where('repair_request_id', $req->id)->firstOrFail();
            $this->actingAs($vendor)->post("/vendor/jobs/{$job->id}/status", ['status' => 'AT_SHOP'])->assertRedirect();
            $this->actingAs($vendor)->post("/vendor/jobs/{$job->id}/status", ['status' => 'REPAIRING'])->assertRedirect();
            $this->actingAs($vendor)->post("/vendor/jobs/{$job->id}/status", ['status' => 'RETURN_SCHEDULED'])->assertRedirect();

            $hasToCust = DeliveryJob::where('repair_request_id', $req->id)->where('direction', 'TO_CUSTOMER')->exists();
            $this->assertSame($c['expectToCust'], $hasToCust);
        }
    }

    /** @test */
    public function spare_parts_rigidity_enforces_courier_only_on_wholesaler_and_creates_only_to_customer_delivery(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true, 'city' => 'Dhaka', 'area' => 'Banani']);

        [$wsVendor, $wsProfile, $wholesaler] = $this->createVendorAndShop([
            'name' => 'WholeParts Hub',
            'categories' => ['SPARE_PARTS'],
            'supports_pickup' => false,
            'supports_onsite_repair' => false,
        ], [
            'courier_pickup' => false,
            'in_shop_repair' => false,
            'spare_parts' => true,
            'provides_fixed_packages' => false,
        ]);

        $wsPart = SparePartListing::create([
            'shop_id' => $wholesaler->id,
            'vendor_profile_id' => $wsProfile->id,
            'slug' => 'ws-bat-' . uniqid(),
            'product_group_key' => 'ws-bat',
            'title' => 'Samsung S23 Battery Pack',
            'part_category' => 'Battery',
            'brand' => 'Samsung',
            'base_price' => 1500,
            'normal_price' => 1500,
            'stock_quantity' => 20,
            'is_active' => true,
        ]);

        // Pure wholesaler rejects IN_SHOP store pickup and rejects COURIER drop-off leg
        $this->actingAs($customer)->postJson('/cart/add', ['spare_part_id' => $wsPart->id, 'quantity' => 1])->assertOk();

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $wholesaler->id,
            'pickup_method' => 'NONE',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'phone' => '01711223344',
        ])->assertSessionHasErrors('return_method');

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $wholesaler->id,
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'area' => 'Banani',
            'address' => 'Banani Road 11, Dhaka',
            'phone' => '01711223344',
        ])->assertSessionHasErrors('pickup_method');

        // Happy spare part courier order creates TO_CUSTOMER (never TO_SHOP)
        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $wholesaler->id,
            'pickup_method' => 'NONE',
            'return_method' => 'COURIER',
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'area' => 'Banani',
            'address' => 'Banani Road 11, Dhaka',
            'phone' => '01711223344',
        ])->assertRedirect();

        $spReq = RepairRequest::latest('id')->firstOrFail();
        $this->assertEquals('NONE', $spReq->pickup_method);
        $this->assertEquals('COURIER', $spReq->return_method);

        $this->actingAs($wsVendor)->post("/vendor/direct-orders/{$spReq->id}/respond", ['decision' => 'accept'])->assertRedirect();
        $this->assertFalse(DeliveryJob::where('repair_request_id', $spReq->id)->where('direction', 'TO_SHOP')->exists());
        $this->assertTrue(DeliveryJob::where('repair_request_id', $spReq->id)->where('direction', 'TO_CUSTOMER')->exists());
    }

    /** @test */
    public function free_courier_voucher_only_discounts_active_logistics_legs_and_cod_settlement_never_double_charges(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true, 'city' => 'Dhaka', 'area' => 'Banani']);
        [$vendor, , $shop] = $this->createVendorAndShop(['area' => 'Gulshan']);
        $pkg = ServicePackage::factory()->create(['title' => 'SSD Thermal Pad Service', 'fixed_price' => 1500]);
        $shop->servicePackages()->syncWithoutDetaching([$pkg->id]);

        Voucher::create([
            'code' => 'FREELEGTEST',
            'title' => 'Free Courier Legs',
            'voucher_type' => Voucher::TYPE_LIMITED_TIME,
            'issuer_type' => Voucher::ISSUER_ADMIN,
            'branch_scope' => Voucher::SCOPE_UNIVERSAL,
            'discount_type' => Voucher::DISCOUNT_FREE_COURIER,
            'discount_value' => 0,
            'min_order_amount' => 0,
            'is_active' => true,
        ]);

        // 1-leg courier order (৳40 logistics) -> voucher saves strictly ৳40 (never ৳80)
        $this->actingAs($customer)->postJson('/cart/add', ['package_id' => $pkg->id, 'shop_id' => $shop->id, 'quantity' => 1])->assertOk();
        $applyResp = $this->actingAs($customer)->postJson('/cart/voucher/apply', [
            'voucher_code' => 'FREELEGTEST',
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'COURIER',
            'delivery_type' => 'REGULAR',
        ])->assertOk();
        $this->assertEquals(40.0, (float) $applyResp->json('discount'));

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'COURIER',
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'area' => 'Banani',
            'address' => 'Banani Road 11, Dhaka',
            'phone' => '01711223344',
        ])->assertRedirect();

        $req = RepairRequest::latest('id')->firstOrFail();
        // 1500 (items) + 40 (logistics) + 120 (8% fee) - 40 (voucher) = 1620.00
        $this->assertEquals(1620.0, (float) $req->quoted_final_amount);

        $this->actingAs($vendor)->post("/vendor/direct-orders/{$req->id}/respond", ['decision' => 'accept'])->assertRedirect();
        $job = RepairJob::where('repair_request_id', $req->id)->firstOrFail();

        // Mark completed -> settleCompletedJobFinancials must settle vendorNet = 1500 (NOT 1620!)
        $this->actingAs($vendor)->post("/vendor/jobs/{$job->id}/status", ['status' => 'COMPLETED'])->assertRedirect();

        $invoice = Invoice::where('repair_request_id', $req->id)->firstOrFail();
        $this->assertEquals(1500.0, (float) $invoice->subtotal_amount);
        $this->assertEquals(40.0, (float) $invoice->delivery_amount);
        $this->assertEquals(120.0, (float) $invoice->commission_amount);
        $this->assertEquals(40.0, (float) $invoice->discount_amount);
        $this->assertEquals(1620.0, (float) $invoice->total_amount);

        $gwBreakdown = PaymentGatewayController::computeCheckoutBreakdown($req->fresh());
        $this->assertEquals(1620.0, (float) $gwBreakdown['total_payable']);

        $pdf = app(PdfInvoiceService::class)->generate($invoice->fresh());
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('Sub Total:', $pdf);

        $vendorEarning = (float) FinancialLedger::where('invoice_id', $invoice->id)
            ->where('entry_type', 'VENDOR_EARNING')
            ->sum('amount');
        $this->assertEquals(1500.0, $vendorEarning);

        $platformFeeCredit = (float) FinancialLedger::where('invoice_id', $invoice->id)
            ->where('entry_type', 'PLATFORM_COMMISSION')
            ->sum('amount');
        $this->assertEquals(120.0, $platformFeeCredit);
    }

    /** @test */
    public function custom_bid_without_delivery_type_defaults_to_regular_courier_and_spare_part_with_install_uses_two_legs(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true, 'city' => 'Dhaka', 'area' => 'Banani']);
        [, $profile, $shop] = $this->createVendorAndShop(['area' => 'Banani']);

        // 1. Custom repair request with null delivery_type defaults to REGULAR (৳80) instead of EXPRESS (৳150)
        $bidReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'MARKETPLACE',
            'requested_shop_id' => $shop->id,
            'title' => 'GPU Reballing',
            'description' => 'No display output',
            'device_type' => 'Laptop',
            'brand' => 'Asus',
            'model_name' => 'ROG Zephyrus',
            'mode' => 'CHECKUP_AND_REPAIR',
            'status' => 'ASSIGNED',
            'preferred_pickup' => true,
            'preferred_service_type' => 'pickup_dropoff',
            'delivery_type' => null,
            'quoted_final_amount' => 2000,
        ]);

        $bidBreakdown = OrderPricingEngine::forRepairRequest($bidReq);
        $this->assertEquals(2000.0, $bidBreakdown['items_subtotal']);
        $this->assertEquals(80.0, $bidBreakdown['logistics_total']);
        $this->assertEquals(160.0, $bidBreakdown['platform_fee']);
        $this->assertEquals(2240.0, $bidBreakdown['total_payable']);

        // 2. Spare part with include_installation = true uses 2-leg repair handover (৳0 in-shop, ৳40 one-leg)
        $part = SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => 'installable-bat-' . uniqid(),
            'product_group_key' => 'installable-bat',
            'title' => 'iPhone 13 Pro Battery Replacement Cell',
            'part_category' => 'Battery',
            'brand' => 'Apple',
            'base_price' => 1800,
            'normal_price' => 1800,
            'assembly_fee' => 300,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($customer)->postJson('/cart/add', [
            'spare_part_id' => $part->id,
            'quantity' => 1,
            'include_installation' => true,
        ])->assertOk();

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'COURIER',
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'area' => 'Banani',
            'address' => 'Banani Road 11, Dhaka',
            'phone' => '01711223344',
        ])->assertRedirect();

        $instReq = RepairRequest::latest('id')->firstOrFail();
        $instBreakdown = OrderPricingEngine::forRepairRequest($instReq);
        // 1800 part + 300 assembly = 2100 items, + 40 one-leg courier, + 8% fee
        $this->assertEquals(2100.0, $instBreakdown['items_subtotal']);
        $this->assertEquals('IN_SHOP', $instBreakdown['pickup_method']);
        $this->assertEquals('COURIER', $instBreakdown['return_method']);
        $this->assertEquals(40.0, $instBreakdown['logistics_total']);
    }

    /** @test */
    public function spare_parts_and_packages_sort_low_to_high_by_subtotal_and_shops_filter_shows_unambiguous_labels(): void
    {
        [, $p1, $s1] = $this->createVendorAndShop(['city' => 'Dhaka', 'area' => 'Banani', 'has_voucher' => true], ['commission_rate' => 8.0]);
        $pkgExpensive = ServicePackage::factory()->create(['title' => 'Expensive Package', 'fixed_price' => 2500]);
        $pkgCheap = ServicePackage::factory()->create(['title' => 'Value Package', 'fixed_price' => 900]);
        $s1->servicePackages()->sync([$pkgExpensive->id, $pkgCheap->id]);

        $spHigh = SparePartListing::create([
            'shop_id' => $s1->id,
            'vendor_profile_id' => $p1->id,
            'slug' => 'sp-high-' . uniqid(),
            'product_group_key' => 'sp-high',
            'title' => 'OLED Display Assembly',
            'part_category' => 'Display & Touch',
            'brand' => 'Samsung',
            'base_price' => 3000,
            'normal_price' => 3000,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        $spLow = SparePartListing::create([
            'shop_id' => $s1->id,
            'vendor_profile_id' => $p1->id,
            'slug' => 'sp-low-' . uniqid(),
            'product_group_key' => 'sp-low',
            'title' => 'Replacement Charging Flex',
            'part_category' => 'Charging Port & Flex',
            'brand' => 'Samsung',
            'base_price' => 600,
            'normal_price' => 600,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        // Unsearched alphabetical spare parts browse has zero Best Deal tags
        $unsearched = $this->get('/spare-parts')->assertOk();
        foreach ($unsearched->viewData('listings')->getCollection() as $uItem) {
            $this->assertFalse((bool) $uItem->is_best_deal);
            $this->assertFalse((bool) $uItem->is_page_best_deal);
        }

        // Lowest price sort uses Sub Total and marks Best Deal on lowest item
        $lowResp = $this->get('/spare-parts?sort=lowest_price')
            ->assertOk()
            ->assertSee('Best Deal')
            ->assertSee('Sub Total');

        $listingsCol = $lowResp->viewData('listings')->getCollection();
        $this->assertTrue((bool) $listingsCol->first()->is_page_best_deal);
        $orderedIds = $listingsCol->pluck('id')->values()->all();
        $this->assertTrue(array_search($spLow->id, $orderedIds, true) < array_search($spHigh->id, $orderedIds, true));

        // Packages Price: Low to High sorts by Sub Total and tags Best Deal
        $pkgResp = $this->get('/packages/catalog?sort=price_low')
            ->assertOk()
            ->assertSee('Sub Total:')
            ->assertSee('Best Deal')
            ->assertDontSee('Feature R8');
        $this->assertTrue((bool) $pkgResp->viewData('packages')->getCollection()->first()->is_best_deal);

        // Shops Offers & savings card uses clean unambiguous labels without Free courier or Feature R6 dev badge
        $this->get('/shops')
            ->assertOk()
            ->assertSee('Shop vouchers')
            ->assertSee('Service deals')
            ->assertSee('Spare parts on sale')
            ->assertDontSee('Free courier')
            ->assertDontSee('Feature R6');
    }
}
