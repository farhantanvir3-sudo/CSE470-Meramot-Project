<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopReview;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SandboxDemoModeTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_DEV_KEY = 'meramot_test_secret_dev_key_9f8e7d6c5b4a3210';

    private function makeUser(string $role, string $email, array $extra = []): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill(array_merge([
            'name' => ucfirst($role) . ' Tester',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'phone' => '01712345678',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ], $extra))->save());
    }

    /** @test */
    public function random_users_cannot_enable_dev_mode_or_sandbox_demo_mode(): void
    {
        config(['app.dev_mode_access_key' => self::TEST_DEV_KEY]);

        $customer = $this->makeUser('customer', 'random.cust@example.org');
        $vendor = $this->makeUser('vendor', 'random.vend@example.org');

        // Guest blocked on query params, POST toggle, OTP feed, inbox, and footer Dev link hidden
        $this->get('/?dev=1&sandbox_demo=1')
            ->assertOk()
            ->assertDontSee('data-sandbox-otp-hud', false)
            ->assertDontSee('CSE 470 Group 6 • Dev Mode')
            ->assertDontSee('Toggle developer presentation mode');

        $this->postJson('/dev/sandbox-demo/toggle', ['enabled' => true])->assertStatus(403);
        $this->getJson('/dev/sandbox-demo/otps')->assertStatus(403);
        $this->get('/dev/sandbox-demo/inbox')->assertStatus(403);

        // Wrong secret key rejected
        $this->withHeader('X-Meramot-Dev-Key', 'wrong_key_1234567890')
            ->postJson('/dev/sandbox-demo/toggle', ['enabled' => true])
            ->assertStatus(403);

        // Random customer and vendor cannot enable either mode
        foreach ([$customer, $vendor] as $user) {
            $this->actingAs($user)
                ->get('/?dev=1&sandbox_demo=1')
                ->assertOk()
                ->assertDontSee('data-sandbox-otp-hud', false)
                ->assertDontSee('CSE 470 Group 6 • Dev Mode');

            $this->actingAs($user)
                ->postJson('/dev/sandbox-demo/toggle', ['enabled' => true])
                ->assertStatus(403);

            $this->actingAs($user)
                ->getJson('/dev/sandbox-demo/otps')
                ->assertStatus(403);
        }
    }

    /** @test */
    public function admin_and_authorized_dev_key_can_toggle_sandbox_demo_and_capture_all_otps(): void
    {
        config(['app.dev_mode_access_key' => self::TEST_DEV_KEY]);

        $admin = $this->makeUser('admin', 'owner.admin@example.org');

        // Admin can toggle ON and sees Dev Mode controls
        $this->actingAs($admin)
            ->postJson('/dev/sandbox-demo/toggle', ['enabled' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'enabled' => true, 'dev_mode' => true]);

        $this->actingAs($admin)
            ->get('/')
            ->assertOk()
            ->assertSee('data-sandbox-otp-hud', false)
            ->assertSee('CSE 470 Group 6 • Dev Mode');

        // Logout clears authorization & mode
        $this->actingAs($admin)->post('/logout')->assertRedirect('/');

        // Authorized dev key via header allows multi-POV customer OTP capture
        $customer = $this->makeUser('customer', 'sandbox.cust@example.org', [
            'is_email_verified' => false,
            'is_phone_verified' => false,
        ]);

        // Bootstrap via ?dev_key redirects cleanly with dev_key stripped from URL
        $this->actingAs($customer)
            ->get('/?dev=1&sandbox_demo=1&dev_key=' . self::TEST_DEV_KEY)
            ->assertRedirect('/?dev=1&sandbox_demo=1');

        $headers = ['X-Meramot-Dev-Key' => self::TEST_DEV_KEY];

        $this->actingAs($customer)
            ->withHeaders($headers)
            ->postJson('/dev/sandbox-demo/toggle', ['enabled' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'enabled' => true, 'dev_mode' => true]);

        // 1. Email verification OTP captured
        $emailOtp = (string) $this->actingAs($customer)
            ->withHeaders($headers)
            ->postJson('/api/verification/send-otp', ['channel' => 'email'])
            ->assertOk()
            ->json('sandbox_otp');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $emailOtp);

        // 2. Phone verification OTP captured
        $phoneOtp = (string) $this->actingAs($customer)
            ->withHeaders($headers)
            ->postJson('/api/verification/send-otp', ['channel' => 'phone', 'phone' => '01712345678'])
            ->assertOk()
            ->json('sandbox_otp');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $phoneOtp);

        // 3. Forgot password OTP captured
        $forgotOtp = (string) $this->actingAs($customer)
            ->withHeaders($headers)
            ->postJson('/forgot-password', ['email' => $customer->email])
            ->assertOk()
            ->json('sandbox_otp');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $forgotOtp);

        // 4. bKash OTP captured while preserving demo_otp === null invariant
        $payment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'amount' => 499,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-SANDBOX-BK1',
            'gateway_response' => json_encode(['mode' => 'bkash_tokenized_init']),
        ]);

        $bkashOtp = (string) $this->actingAs($customer)
            ->withHeaders($headers)
            ->postJson("/payment/bkash/{$payment->transaction_reference}/send-otp", [
                'phone' => '01712345678',
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'demo_otp' => null,
            ])
            ->json('sandbox_otp');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $bkashOtp);

        // Verify OTP feed contains all 4 captured codes
        $feed = $this->actingAs($customer)
            ->withHeaders($headers)
            ->getJson('/dev/sandbox-demo/otps')
            ->assertOk()
            ->json('otps');
        $codes = array_column($feed, 'code');
        $this->assertContains($emailOtp, $codes);
        $this->assertContains($phoneOtp, $codes);
        $this->assertContains($forgotOtp, $codes);
        $this->assertContains($bkashOtp, $codes);

        // HUD renders and standalone inbox returns 200
        $this->actingAs($customer)->withHeaders($headers)->get('/')->assertOk()->assertSee('data-sandbox-otp-hud', false);
        $this->actingAs($customer)->withHeaders($headers)->get('/dev/sandbox-demo/inbox')->assertOk()->assertSee('Session OTP Inbox');

        // Turning OFF purges OTPs and blocks endpoint again
        $this->actingAs($customer)
            ->withHeaders($headers)
            ->postJson('/dev/sandbox-demo/toggle', ['enabled' => false])
            ->assertOk()
            ->assertJson(['ok' => true, 'enabled' => false]);

        $this->actingAs($customer)->withHeaders($headers)->getJson('/dev/sandbox-demo/otps')->assertStatus(403);
    }

    /** @test */
    public function vendor_reviews_page_enforces_roles_filters_and_idor_protection(): void
    {
        $customer = $this->makeUser('customer', 'rev.cust@example.org');
        $vendor1 = $this->makeUser('vendor', 'rev.v1@example.org');
        $vendor2 = $this->makeUser('vendor', 'rev.v2@example.org');

        $vp1 = VendorProfile::create([
            'user_id' => $vendor1->id,
            'shop_name' => 'Alpha Repair Hub',
            'canonical_brand_name' => 'Alpha Repair Hub',
            'verification_status' => 'approved',
        ]);
        $vp2 = VendorProfile::create([
            'user_id' => $vendor2->id,
            'shop_name' => 'Beta Repair Hub',
            'canonical_brand_name' => 'Beta Repair Hub',
            'verification_status' => 'approved',
        ]);

        $shop1 = RepairShop::create([
            'vendor_profile_id' => $vp1->id,
            'name' => 'Alpha Repair Hub',
            'slug' => 'alpha-repair-hub',
            'area' => 'Banani',
            'city' => 'Dhaka',
            'is_active' => true,
            'is_public' => true,
        ]);
        $shop2 = RepairShop::create([
            'vendor_profile_id' => $vp2->id,
            'name' => 'Beta Repair Hub',
            'slug' => 'beta-repair-hub',
            'area' => 'Uttara',
            'city' => 'Dhaka',
            'is_active' => true,
            'is_public' => true,
        ]);

        ShopReview::create([
            'repair_shop_id' => $shop1->id,
            'customer_id' => $customer->id,
            'rating' => 5,
            'review_comment' => 'Crystal clear OLED replacement and fast bench turnaround.',
            'is_verified_purchase' => true,
            'is_hidden' => false,
        ]);
        ShopReview::create([
            'repair_shop_id' => $shop1->id,
            'customer_id' => $customer->id,
            'rating' => 2,
            'review_comment' => 'Delayed pickup handoff took longer than expected.',
            'is_verified_purchase' => false,
            'is_hidden' => false,
        ]);
        ShopReview::create([
            'repair_shop_id' => $shop2->id,
            'customer_id' => $customer->id,
            'rating' => 5,
            'review_comment' => 'Foreign shop secret review should never leak to vendor 1.',
            'is_verified_purchase' => true,
            'is_hidden' => false,
        ]);

        $this->get('/vendor/reviews')->assertRedirect('/login');
        $this->actingAs($customer)->get('/vendor/reviews')->assertStatus(403);

        $this->actingAs($vendor1)
            ->get('/vendor/reviews')
            ->assertOk()
            ->assertSee('Crystal clear OLED replacement')
            ->assertSee('Delayed pickup handoff')
            ->assertDontSee('Foreign shop secret review');

        $this->actingAs($vendor1)
            ->get('/vendor/reviews?rating=5')
            ->assertOk()
            ->assertSee('Crystal clear OLED replacement')
            ->assertDontSee('Delayed pickup handoff');

        $this->actingAs($vendor1)
            ->get('/vendor/reviews?shop_id=' . $shop2->id)
            ->assertStatus(404);
    }

    /** @test */
    public function spare_parts_with_installation_catalog_filters_eligible_installable_parts_only(): void
    {
        $vRepair = $this->makeUser('vendor', 'inst.repair@example.org');
        $vWholesale = $this->makeUser('vendor', 'inst.whole@example.org');

        $vpRepair = VendorProfile::create([
            'user_id' => $vRepair->id,
            'shop_name' => 'Install Capable Workshop',
            'verification_status' => 'approved',
        ]);
        $vpWhole = VendorProfile::create([
            'user_id' => $vWholesale->id,
            'shop_name' => 'Parts Only Depot',
            'verification_status' => 'approved',
        ]);

        $repairShop = RepairShop::create([
            'vendor_profile_id' => $vpRepair->id,
            'name' => 'Install Capable Workshop',
            'slug' => 'install-capable-workshop',
            'area' => 'Banani',
            'city' => 'Dhaka',
            'categories' => ['IN_SHOP_REPAIR', 'SPARE_PARTS'],
            'is_active' => true,
            'is_public' => true,
        ]);
        $wholeShop = RepairShop::create([
            'vendor_profile_id' => $vpWhole->id,
            'name' => 'Parts Only Depot',
            'slug' => 'parts-only-depot',
            'area' => 'Gulshan',
            'city' => 'Dhaka',
            'categories' => ['SPARE_PARTS'],
            'is_active' => true,
            'is_public' => true,
        ]);

        SparePartListing::create([
            'shop_id' => $repairShop->id,
            'vendor_profile_id' => $vpRepair->id,
            'slug' => 'iphone-14-oled-installable',
            'product_group_key' => 'iphone-14-oled',
            'title' => 'iPhone 14 Original OLED Display Assembly',
            'part_category' => 'Display & Touch',
            'brand' => 'Apple',
            'base_price' => 8500,
            'assembly_fee' => 500,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        SparePartListing::create([
            'shop_id' => $repairShop->id,
            'vendor_profile_id' => $vpRepair->id,
            'slug' => 'precision-solder-flux-tool',
            'product_group_key' => 'solder-flux',
            'title' => 'Precision Soldering Flux Paste 50g',
            'part_category' => 'Tools, Consumables & Soldering',
            'brand' => 'Universal',
            'base_price' => 350,
            'stock_quantity' => 25,
            'is_active' => true,
        ]);

        SparePartListing::create([
            'shop_id' => $wholeShop->id,
            'vendor_profile_id' => $vpWhole->id,
            'slug' => 'wholesaler-only-battery',
            'product_group_key' => 'wholesale-bat',
            'title' => 'Samsung S23 Replacement Battery Wholesale',
            'part_category' => 'Battery',
            'brand' => 'Samsung',
            'base_price' => 1800,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);

        $this->get('/spare-parts?with_installation=1')
            ->assertOk()
            ->assertSee('iPhone 14 Original OLED Display Assembly')
            ->assertSee('+৳500 Install')
            ->assertDontSee('Precision Soldering Flux Paste 50g')
            ->assertDontSee('Samsung S23 Replacement Battery Wholesale');
    }

    /** @test */
    public function legal_pages_home_console_hub_and_customer_profile_reviews_render_cleanly(): void
    {
        $this->get('/terms')
            ->assertOk()
            ->assertSee('Terms &amp; Conditions and Refund Policy', false)
            ->assertSee('id="refund"', false);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('Meramot Privacy Policy');

        ServicePackage::create([
            'title' => 'Windows & OS Clean Installation',
            'description' => 'Fresh OS install and driver tuning.',
            'device_category' => 'Laptop & PC',
            'fixed_price' => 1400,
            'estimated_turnaround_hours' => 2,
            'warranty_months' => 2,
            'is_popular' => true,
            'is_active' => true,
        ]);

        $homeHtml = (string) $this->get('/')
            ->assertOk()
            ->assertDontSee('data-home-quick-launch', false)
            ->assertSee('data-home-popular-packages', false)
            ->assertSee('Windows & OS Clean Installation')
            ->assertSee('Laptop & PC')
            ->assertSee('৳1,400')
            ->getContent();

        $this->assertMatchesRegularExpression('/<section[^>]*data-home-popular-packages[^>]*>(.*?)<\/section>/s', $homeHtml);
        preg_match('/<section[^>]*data-home-popular-packages[^>]*>(.*?)<\/section>/s', $homeHtml, $pkgSectionMatch);
        $this->assertStringNotContainsString('>৳0<', $pkgSectionMatch[1] ?? '');

        $customer = $this->makeUser('customer', 'prof.cust@example.org');
        $this->actingAs($customer)
            ->get('/profile')
            ->assertOk()
            ->assertSee('id="my-reviews"', false)
            ->assertSee('My Workshop Reviews');
    }
}
