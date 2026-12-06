<?php

namespace Tests\Feature;

use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\User;
use App\Models\VendorProfile;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VendorServiceDealsTest extends TestCase
{
    use RefreshDatabase;

    private function createApprovedMultiBranchVendor(): array
    {
        $vendor = User::factory()->create([
            'role' => 'vendor',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_active' => true,
        ]);

        $profile = VendorProfile::create([
            'user_id' => $vendor->id,
            'owner_name' => $vendor->name,
            'business_email' => $vendor->email,
            'phone' => '01711223344',
            'shop_name' => 'DealCraft Studio',
            'brand_name' => 'DealCraft Studio',
            'is_branched' => true,
            'business_license_no' => 'TRAD/DNCC/112233',
            'nid_number' => '1994112233445',
            'verification_status' => 'approved',
            'warranty_agreement_accepted' => true,
            'warranty_agreement_accepted_at' => now(),
            'shop_address' => 'Road 11, Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'provides_fixed_packages' => true,
        ]);

        $bananiShop = RepairShop::factory()->create([
            'vendor_profile_id' => $profile->id,
            'name' => 'DealCraft Studio',
            'slug' => 'dealcraft-banani-' . uniqid(),
            'is_branch' => true,
            'branch_name' => 'Banani HQ',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'has_deals' => false,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'is_active' => true,
            'is_public' => true,
        ]);

        $dhanmondiShop = RepairShop::factory()->create([
            'vendor_profile_id' => $profile->id,
            'name' => 'DealCraft Studio',
            'slug' => 'dealcraft-dhanmondi-' . uniqid(),
            'is_branch' => true,
            'branch_name' => 'Dhanmondi 27',
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'address' => 'Road 27, Dhanmondi, Dhaka',
            'latitude' => 23.7510,
            'longitude' => 90.3730,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'has_deals' => false,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'is_active' => true,
            'is_public' => true,
        ]);

        return [$vendor, $profile, $bananiShop, $dhanmondiShop];
    }

    public function test_vendor_can_manage_fixed_package_deals_across_branches_with_validation(): void
    {
        [$vendor, , $bananiShop, $dhanmondiShop] = $this->createApprovedMultiBranchVendor();
        $otherVendor = User::factory()->create(['role' => 'vendor']);
        VendorProfile::create([
            'user_id' => $otherVendor->id,
            'owner_name' => $otherVendor->name,
            'business_email' => $otherVendor->email,
            'phone' => '01788990011',
            'shop_name' => 'Rival Workshop',
            'verification_status' => 'approved',
            'warranty_agreement_accepted' => true,
            'city' => 'Dhaka',
            'area' => 'Banani',
        ]);

        $pkg = ServicePackage::factory()->create([
            'title' => 'Thermal Repasting & Internal Dust Deep Clean',
            'device_category' => 'Laptop',
            'fixed_price' => 1500,
            'is_active' => true,
        ]);
        $unattachedPkg = ServicePackage::factory()->create([
            'title' => 'Dual-Boot Linux Setup',
            'device_category' => 'Laptop',
            'fixed_price' => 2000,
            'is_active' => true,
        ]);

        $bananiShop->servicePackages()->attach($pkg->id);
        $dhanmondiShop->servicePackages()->attach($pkg->id);

        // Vendor dashboard renders Services & Deals tab cleanly
        $this->actingAs($vendor)->get('/vendor/dashboard?tab=services_deals')
            ->assertOk()
            ->assertSee('Services &amp; Fixed Package Deals', false)
            ->assertSee($pkg->title);

        // Validation rejects deal_price >= normal_price
        $this->actingAs($vendor)->putJson("/vendor/service-deals/packages/{$pkg->id}", [
            'shop_id' => $bananiShop->id,
            'deal_enabled' => '1',
            'deal_price' => 1500,
        ])->assertStatus(422)->assertJsonValidationErrors(['deal_price']);

        // Validation rejects invalid date window (end <= start)
        $this->actingAs($vendor)->putJson("/vendor/service-deals/packages/{$pkg->id}", [
            'shop_id' => $bananiShop->id,
            'deal_enabled' => '1',
            'deal_price' => 1200,
            'deal_starts_at' => now()->addDays(5)->format('Y-m-d\TH:i'),
            'deal_ends_at' => now()->addDays(2)->format('Y-m-d\TH:i'),
        ])->assertStatus(422)->assertJsonValidationErrors(['deal_ends_at']);

        // Validation rejects unattached package
        $this->actingAs($vendor)->putJson("/vendor/service-deals/packages/{$unattachedPkg->id}", [
            'shop_id' => $bananiShop->id,
            'deal_enabled' => '1',
            'deal_price' => 1500,
        ])->assertStatus(422)->assertJsonValidationErrors(['shop_id']);

        // Other vendor cannot modify Banani shop's package deal
        $this->actingAs($otherVendor)->putJson("/vendor/service-deals/packages/{$pkg->id}", [
            'shop_id' => $bananiShop->id,
            'deal_enabled' => '1',
            'deal_price' => 1100,
        ])->assertStatus(422)->assertJsonValidationErrors(['shop_id']);

        // Vendor sets indefinite deal using fixed deal_price on Banani branch only
        $this->actingAs($vendor)->put("/vendor/service-deals/packages/{$pkg->id}", [
            'shop_id' => $bananiShop->id,
            'deal_enabled' => '1',
            'deal_price' => 1200,
            'return_shop_id' => (string) $bananiShop->id,
        ])->assertRedirect(route('vendor.dashboard', [
            'tab' => 'services_deals',
            'shop_id' => (string) $bananiShop->id,
        ]));

        $this->assertTrue((bool) $bananiShop->fresh()->has_deals);
        $this->assertFalse((bool) $dhanmondiShop->fresh()->has_deals);
        $this->assertEquals(1200.0, $pkg->effectivePriceForShop($bananiShop));
        $this->assertEquals(1500.0, $pkg->effectivePriceForShop($dhanmondiShop));

        // Vendor applies percentage deal across all branches offering the package
        $this->actingAs($vendor)->putJson("/vendor/service-deals/packages/{$pkg->id}", [
            'shop_id' => $bananiShop->id,
            'apply_all_branches' => '1',
            'deal_enabled' => '1',
            'deal_discount_pct' => 20,
            'deal_starts_at' => now()->subHour()->format('Y-m-d\TH:i'),
            'deal_ends_at' => now()->addDays(10)->format('Y-m-d\TH:i'),
        ])->assertOk();

        $this->assertEquals(1200.0, $pkg->effectivePriceForShop($bananiShop));
        $this->assertEquals(1200.0, $pkg->effectivePriceForShop($dhanmondiShop));
        $this->assertTrue($bananiShop->fresh()->hasActiveServiceDeals());
        $this->assertTrue($dhanmondiShop->fresh()->hasActiveServiceDeals());

        // 1-click toggle turns off deal on Dhanmondi branch only
        $this->actingAs($vendor)->post("/vendor/service-deals/packages/{$pkg->id}/toggle", [
            'shop_id' => $dhanmondiShop->id,
        ])->assertRedirect();

        $this->assertEquals(1200.0, $pkg->effectivePriceForShop($bananiShop));
        $this->assertEquals(1500.0, $pkg->effectivePriceForShop($dhanmondiShop));
        $this->assertFalse($dhanmondiShop->fresh()->hasActiveServiceDeals());
    }

    public function test_vendor_can_set_and_toggle_shop_service_deal_and_preserve_regular_price(): void
    {
        [$vendor, , $bananiShop] = $this->createApprovedMultiBranchVendor();

        $service = ShopService::create([
            'shop_id' => $bananiShop->id,
            'slug' => 'macbook-keyboard-replacement',
            'name' => 'MacBook Keyboard Replacement',
            'short_description' => 'Full top-case scissor switch keyboard replacement.',
            'device_type' => 'Laptop',
            'issue_category' => 'Keyboard',
            'pricing_type' => 'FIXED',
            'base_price' => 4500,
            'is_active' => true,
        ]);

        $this->actingAs($vendor)->putJson("/vendor/service-deals/services/{$service->id}", [
            'deal_enabled' => '1',
            'deal_price' => 3600,
        ])->assertOk();

        $service->refresh();
        $this->assertTrue($service->deal_enabled);
        $this->assertEquals(4500.0, (float) $service->base_price);
        $this->assertEquals(4500.0, (float) $service->regular_price);
        $this->assertEquals(3600.0, $service->effectivePrice());
        $this->assertSame(20, $service->effectiveDiscountPct());
        $this->assertTrue($bananiShop->fresh()->hasActiveServiceDeals());

        $this->actingAs($vendor)->post("/vendor/service-deals/services/{$service->id}/toggle")
            ->assertRedirect();

        $service->refresh();
        $this->assertFalse($service->deal_enabled);
        $this->assertEquals(4500.0, $service->effectivePrice());
        $this->assertFalse($bananiShop->fresh()->hasActiveServiceDeals());
    }

    public function test_storefront_catalog_cart_and_checkout_enforce_package_and_service_deal_prices_and_expiry(): void
    {
        [$vendor, , $bananiShop, $dhanmondiShop] = $this->createApprovedMultiBranchVendor();
        $customer = User::factory()->create([
            'role' => 'customer',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'phone' => '01722334455',
            'is_active' => true,
        ]);

        $pkg = ServicePackage::factory()->create([
            'title' => 'SSD / HDD Cloning & Migration',
            'device_category' => 'Laptop',
            'fixed_price' => 2000,
            'is_active' => true,
        ]);
        $normalPkg = ServicePackage::factory()->create([
            'title' => 'BIOS Firmware Recovery',
            'device_category' => 'Laptop',
            'fixed_price' => 1400,
            'is_active' => true,
        ]);

        $bananiShop->servicePackages()->attach($pkg->id);
        $dhanmondiShop->servicePackages()->attach($pkg->id);
        $dhanmondiShop->servicePackages()->attach($normalPkg->id);

        // Set 25% deal on Banani branch ONLY (2000 -> 1500)
        $this->actingAs($vendor)->putJson("/vendor/service-deals/packages/{$pkg->id}", [
            'shop_id' => $bananiShop->id,
            'deal_enabled' => '1',
            'deal_price' => 1500,
        ])->assertOk();

        // 1. /shops/{slug} shows strikethrough 2,000 + 1,500 + Active Deal badge; /shops/explore?deals=true includes Banani & excludes Dhanmondi
        $this->get("/shops/{$bananiShop->slug}")
            ->assertOk()
            ->assertSee('data-badge="active-deal"', false)
            ->assertSee('data-service-deal-badge', false)
            ->assertSee('25% OFF')
            ->assertSee('2,000')
            ->assertSee('1,500');

        $this->get('/shops/explore?deals=true')
            ->assertOk()
            ->assertSee('Banani HQ')
            ->assertDontSee('Dhanmondi 27');

        $apiDeals = $this->getJson('/api/shops/search?deals=true')->assertOk();
        $this->assertTrue(collect($apiDeals->json('data.data'))->contains('id', $bananiShop->id));

        // 2. /packages/catalog?deals=1 shows only the package with an active deal and displays Deal!
        $this->get('/packages/catalog?deals=1')
            ->assertOk()
            ->assertSee($pkg->title)
            ->assertDontSee($normalPkg->title)
            ->assertSee('1,500')
            ->assertSee('Deal!');

        // 3. Adding fixed package at Banani charges ৳1,500 (deal price); switching workshop to Dhanmondi re-prices to ৳2,000
        $this->actingAs($customer)->postJson('/cart/add', [
            'package_id' => $pkg->id,
            'shop_id' => $bananiShop->id,
            'quantity' => 1,
        ])->assertOk();

        $this->assertEquals(1500.0, (float) session('cart')[$pkg->id]['price']);
        $this->actingAs($customer)->get('/cart')
            ->assertOk()
            ->assertSee('1,500')
            ->assertSee('Deal! 25% OFF');

        // Switch workshop in cart -> Dhanmondi (no deal) updates price back to ৳2,000
        $this->actingAs($customer)->post('/cart/shop', [
            'shop_id' => $dhanmondiShop->id,
        ])->assertRedirect('/cart');
        $this->assertEquals(2000.0, (float) session('cart')[$pkg->id]['price']);

        // Switch back to Banani -> restores ৳1,500 and places checkout order at authoritative deal price
        $this->actingAs($customer)->post('/cart/shop', [
            'shop_id' => $bananiShop->id,
        ])->assertRedirect('/cart');
        $this->assertEquals(1500.0, (float) session('cart')[$pkg->id]['price']);

        $this->actingAs($customer)->get('/cart/checkout')
            ->assertOk()
            ->assertSee('1,500');

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $bananiShop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'phone' => '01722334455',
        ])->assertRedirect();

        $job = RepairJob::where('shop_id', $bananiShop->id)->latest('id')->firstOrFail();
        $this->assertEquals(1500.0, (float) ($job->final_quote_items[0]['price'] ?? 0));
        $this->assertEquals(1620.0, (float) $job->final_quoted_amount);

        // 4. Expiring deal reverts shop & cart prices to 2,000 automatically
        DB::table('repair_shop_service_package')
            ->where('repair_shop_id', $bananiShop->id)
            ->where('service_package_id', $pkg->id)
            ->update(['deal_ends_at' => now()->subMinute()]);

        $this->assertFalse($bananiShop->fresh()->hasActiveServiceDeals());
        $this->assertEquals(2000.0, $pkg->effectivePriceForShop($bananiShop));

        // 5. ShopService with active deal also charges deal price when added to cart
        $svc = ShopService::create([
            'shop_id' => $bananiShop->id,
            'slug' => 'iphone-battery-swap',
            'name' => 'iPhone Battery Swap',
            'pricing_type' => 'FIXED',
            'base_price' => 3000,
            'regular_price' => 3000,
            'deal_enabled' => true,
            'deal_price' => 2400,
            'deal_discount_pct' => 20,
            'is_active' => true,
        ]);

        $this->actingAs($customer)->postJson('/cart/add', [
            'shop_id' => $bananiShop->id,
            'service_name' => $svc->name,
            'price' => 3000,
            'quantity' => 1,
        ])->assertOk();

        $cart = session('cart');
        $svcItem = collect($cart)->firstWhere('source', 'SHOP_SERVICE');
        $this->assertNotNull($svcItem);
        $this->assertEquals(2400.0, (float) $svcItem['price']);
        $this->assertTrue((bool) $svcItem['has_active_offer']);
    }

    public function test_seeder_populates_service_and_package_deals_without_breaking_uttara_voucher_test(): void
    {
        $this->seed(DatabaseSeeder::class);

        $protechBanani = RepairShop::where('slug', 'protech-solutions')->firstOrFail();
        $protechUttara = RepairShop::where('slug', 'protech-solutions-uttara')->firstOrFail();

        $this->assertTrue((bool) $protechBanani->has_deals);
        $this->assertTrue($protechBanani->hasActiveServiceDeals());
        $this->assertTrue(
            DB::table('repair_shop_service_package')
                ->where('repair_shop_id', $protechBanani->id)
                ->where('deal_enabled', true)
                ->exists()
        );

        // Keep ProTech Uttara free of service/package deals for VoucherSystemEndToEndTest isolation
        $this->assertFalse((bool) $protechUttara->has_deals);
        $this->assertFalse($protechUttara->hasActiveServiceDeals());
    }
}
