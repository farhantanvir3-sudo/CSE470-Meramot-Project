<?php

namespace Tests\Feature;

use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CartAuthGuardAndConfirmCountdownTest extends TestCase
{
    use RefreshDatabase;

    private function seedShopAndPackage(): array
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
            'shop_name' => 'CareFix Workshop',
            'brand_name' => 'CareFix Workshop',
            'business_license_no' => 'TRAD/DNCC/556677',
            'nid_number' => '1993112233445',
            'verification_status' => 'approved',
            'warranty_agreement_accepted' => true,
            'warranty_agreement_accepted_at' => now(),
            'shop_address' => 'Road 11, Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'provides_fixed_packages' => true,
        ]);

        $shop = RepairShop::factory()->create([
            'vendor_profile_id' => $profile->id,
            'name' => 'CareFix Workshop',
            'slug' => 'carefix-banani-' . uniqid(),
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

        $package = ServicePackage::factory()->create([
            'title' => 'Battery Replacement',
            'fixed_price' => 1200,
            'is_active' => true,
        ]);

        $shop->servicePackages()->attach($package->id);

        return [$shop, $package];
    }

    public function test_guest_post_to_place_order_redirects_to_login_and_creates_no_orders(): void
    {
        [$shop, $package] = $this->seedShopAndPackage();

        // Seed another customer to prove guest never falls back to the first customer row.
        User::factory()->create(['role' => 'customer', 'is_active' => true]);

        $this->post('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
            'quantity' => 1,
        ])->assertRedirect();

        $ordersBefore = RepairRequest::count();

        $resp = $this->from('/cart')->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'phone' => '01712345678',
        ]);

        $resp->assertRedirect(route('login', ['intended' => '/cart']));
        $resp->assertSessionHas('warning', 'You need to sign in first to confirm your order.');
        $this->assertSame('/cart', session('url.intended'));
        $this->assertSame($ordersBefore, RepairRequest::count());

        // Referer from /cart/checkout preserves /cart/checkout as intended URL
        $checkoutResp = $this->from('/cart/checkout')->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'phone' => '01712345678',
        ]);

        $checkoutResp->assertRedirect(route('login', ['intended' => '/cart/checkout']));
        $this->assertSame('/cart/checkout', session('url.intended'));
        $this->assertSame($ordersBefore, RepairRequest::count());
    }

    public function test_guest_json_post_to_place_order_returns_401_and_creates_no_orders(): void
    {
        [$shop, $package] = $this->seedShopAndPackage();
        User::factory()->create(['role' => 'customer', 'is_active' => true]);

        $this->postJson('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
            'quantity' => 1,
        ])->assertOk();

        $ordersBefore = RepairRequest::count();

        $resp = $this->from('/cart')->postJson('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'CASH',
            'phone' => '01712345678',
        ]);

        $resp->assertStatus(401)
            ->assertJson([
                'message' => 'You need to sign in first to confirm your order.',
                'login_url' => route('login', ['intended' => '/cart']),
            ]);
        $this->assertSame($ordersBefore, RepairRequest::count());
    }

    public function test_guest_cart_and_checkout_render_confirm_button_signin_modal_and_no_hardcoded_address(): void
    {
        [$shop, $package] = $this->seedShopAndPackage();

        $this->post('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
            'quantity' => 1,
        ])->assertRedirect();

        foreach (['/cart', '/cart/checkout'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();

            $this->assertStringContainsString('Everything looks good?', $html);
            $this->assertStringContainsString('Sign in required', $html);
            $this->assertStringContainsString('Confirm', $html);
            $this->assertStringNotContainsString('Confirm Booking', $html);
            $this->assertStringNotContainsString('House 12, Road 11, Banani, Dhaka', $html);
            $this->assertStringNotContainsString('value="01712345678"', $html);
        }
    }

    public function test_guest_adds_to_cart_logs_in_with_intended_cart_and_preserves_session_cart(): void
    {
        [$shop, $package] = $this->seedShopAndPackage();

        $customer = User::factory()->create([
            'role' => 'customer',
            'email' => 'cartbuyer@example.com',
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);

        $this->post('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
            'quantity' => 1,
        ])->assertRedirect();

        $this->assertNotEmpty(session('cart'));

        $this->get('/login?intended=/cart')->assertOk();
        $this->assertSame('/cart', session('url.intended'));

        $loginResp = $this->post('/login', [
            'identifier' => 'cartbuyer@example.com',
            'password' => 'SecretPass123!',
        ]);

        $loginResp->assertRedirect('/cart');
        $this->assertAuthenticatedAs($customer);
        $this->assertNotEmpty(session('cart'));
    }

    public function test_login_ignores_unsafe_external_intended_urls(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'email' => 'safeintended@example.com',
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);

        $this->get('/login?intended=https://evil.example/phish')->assertOk();
        $this->assertNull(session('url.intended'));

        $this->get('/login?intended=//evil.example')->assertOk();
        $this->assertNull(session('url.intended'));

        $this->post('/login', [
            'identifier' => 'safeintended@example.com',
            'password' => 'SecretPass123!',
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($customer);
    }

    public function test_signed_in_customer_saved_profile_address_is_wired_without_banani_fallback(): void
    {
        [$shop, $package] = $this->seedShopAndPackage();

        $withAddress = User::factory()->create([
            'role' => 'customer',
            'address' => 'Flat 4B, 78 Satmasjid Road, Dhanmondi',
            'area' => 'Dhanmondi',
            'is_active' => true,
        ]);

        $this->actingAs($withAddress)->post('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
            'quantity' => 1,
        ])->assertRedirect();

        $withAddrHtml = $this->actingAs($withAddress)->get('/cart')->assertOk()->getContent();
        $this->assertStringContainsString('Flat 4B, 78 Satmasjid Road, Dhanmondi', $withAddrHtml);
        $this->assertStringNotContainsString('House 12, Road 11, Banani, Dhaka', $withAddrHtml);

        $withoutAddress = User::factory()->create([
            'role' => 'customer',
            'address' => null,
            'area' => 'Banani',
            'is_active' => true,
        ]);

        $noAddrHtml = $this->actingAs($withoutAddress)
            ->withSession([
                'cart' => session('cart'),
                'cart_shop_id' => $shop->id,
                'cart_shop_locked' => true,
            ])
            ->get('/cart')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString("savedProfileAddress: ''", $noAddrHtml);
        $this->assertStringNotContainsString('House 12, Road 11, Banani, Dhaka', $noAddrHtml);
    }
}
