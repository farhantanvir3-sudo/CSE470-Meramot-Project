<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminLedgerController;
use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SearchAndPerformanceOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private const ONE_BY_ONE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function createUser(string $role = 'customer'): User
    {
        $unique = Str::lower(Str::random(7));

        return tap(new User(), fn (User $u) => $u->forceFill([
            'name' => ucfirst($role) . ' ' . $unique,
            'username' => $role . '_' . $unique,
            'email' => "{$role}-{$unique}@example.org",
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'phone' => '017' . random_int(10000000, 99999999),
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());
    }

    private function createApprovedShopFixture(string $namePrefix = 'Dhaka Fix', string $city = 'Dhaka', ?string $logoUrl = null): array
    {
        $suffix = Str::lower(Str::random(5));
        $vendorUser = $this->createUser('vendor');

        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'alert_phone' => $vendorUser->phone,
            'shop_name' => "{$namePrefix} {$suffix}",
            'brand_name' => $namePrefix,
            'business_license_no' => 'TRD-' . random_int(10000, 99999),
            'nid_number' => '1990' . random_int(100000, 999999),
            'verification_status' => 'approved',
            'city' => $city,
            'area' => 'Banani',
            'categories' => ['Mobile Phone', 'COURIER_PICKUP', 'IN_SHOP_REPAIR'],
            'specialties' => ['Screen Replacement'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'commission_rate' => 8.0,
            'rating' => 4.8,
            'logo_url' => $logoUrl,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => $profile->shop_name,
            'slug' => Str::slug($profile->shop_name) . '-' . $suffix,
            'city' => $city,
            'area' => 'Banani',
            'address' => "Road 11, Banani, {$city}",
            'phone' => $vendorUser->phone,
            'email' => $vendorUser->email,
            'logo_url' => $logoUrl,
            'categories' => ['Mobile Phone', 'COURIER_PICKUP', 'IN_SHOP_REPAIR'],
            'specialties' => ['Screen Replacement'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'rating' => 4.8,
            'is_active' => true,
            'is_public' => true,
            'is_featured' => true,
            'setup_complete' => true,
        ]);

        return [$vendorUser, $profile, $shop];
    }

    private function seedShopLedgerAndPayout(RepairShop $shop, User $customer, float $amount = 1000.00): void
    {
        $req = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'Perf Audit Repair ' . $shop->id,
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 13',
            'issue_description' => 'Display check',
            'mode' => 'DIRECT_REPAIR',
            'status' => 'COMPLETED',
            'pickup_address' => 'Banani, Dhaka',
            'contact_phone' => $customer->phone,
            'quoted_final_amount' => $amount,
        ]);

        $invoice = Invoice::create([
            'repair_request_id' => $req->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-PERF-' . $shop->id . '-' . strtoupper(Str::random(4)),
            'subtotal_amount' => $amount,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => round($amount * 0.08, 2),
            'total_amount' => round($amount * 1.08, 2),
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);

        $payment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req->id,
            'invoice_id' => $invoice->id,
            'amount' => $invoice->total_amount,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'transaction_reference' => 'MRM-PERF-' . $shop->id . '-' . strtoupper(Str::random(5)),
            'paid_at' => now(),
        ]);

        AdminLedgerController::settleOrderWithCommission(
            $amount,
            $shop->id,
            $payment->id,
            $invoice->id,
            0.08,
            "Perf fixture settlement {$shop->id}"
        );

        VendorPayout::create([
            'shop_id' => $shop->id,
            'amount' => round($amount * 0.5, 2),
            'gross_reference_amount' => $amount,
            'commission_deducted' => round($amount * 0.08, 2),
            'currency' => 'BDT',
            'payout_method' => 'BKASH',
            'payout_account' => '01712345678',
            'status' => 'PENDING',
            'reference_code' => 'VND-PERF-' . $shop->id . '-' . strtoupper(Str::random(4)),
        ]);
    }

    private function countQueriesFor(callable $fn): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $fn();
        } finally {
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return $count;
    }

    /** @test */
    public function media_proxy_serves_raster_shop_logo_with_cache_and_security_headers_and_blocks_svg()
    {
        $pngDataUri = 'data:image/png;base64,' . self::ONE_BY_ONE_PNG_BASE64;
        [, , $shop] = $this->createApprovedShopFixture('Media Raster', 'Dhaka', $pngDataUri);

        $this->assertStringContainsString('/media/shops/' . $shop->id . '/logo', (string) $shop->display_logo_src);

        $resp = $this->get($shop->display_logo_src);
        $resp->assertStatus(200);
        $this->assertSame('image/png', strtolower((string) $resp->headers->get('Content-Type')));
        $this->assertNotEmpty($resp->headers->get('ETag'), 'Media proxy must return ETag header');

        $cacheControl = strtolower((string) $resp->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('immutable', $cacheControl);

        $this->assertSame('nosniff', strtolower((string) $resp->headers->get('X-Content-Type-Options')));
        $csp = strtolower((string) $resp->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString('sandbox', $csp);
        $this->assertSame(base64_decode(self::ONE_BY_ONE_PNG_BASE64), $resp->getContent());

        // SVG XSS payload must NEVER be served inline with 200
        [, , $svgShop] = $this->createApprovedShopFixture(
            'Media SVG',
            'Dhaka',
            'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>')
        );
        $this->assertStringNotContainsString('data:image/svg+xml', (string) $svgShop->display_logo_src);

        $svgResp = $this->get("/media/shops/{$svgShop->id}/logo");
        $this->assertNotEquals(200, $svgResp->status());

        // Non-numeric shop id must return 404 (not 500)
        $this->get('/media/shops/abc/logo')->assertStatus(404);
    }

    /** @test */
    public function storefront_pages_do_not_inline_base64_shop_logos_and_preserve_r4_design_markers()
    {
        $largeBase64 = 'data:image/png;base64,' . base64_encode(str_repeat(base64_decode(self::ONE_BY_ONE_PNG_BASE64), 300));
        [, $profile, $shop] = $this->createApprovedShopFixture('External Logo Hub', 'Dhaka', $largeBase64);

        $pkg = ServicePackage::create([
            'title' => 'iPhone 13 Display Repair',
            'device_category' => 'Mobile Phone',
            'description' => 'Fast screen replacement package',
            'fixed_price' => 3500.00,
            'estimated_hours' => 2,
            'is_active' => true,
            'is_popular' => true,
        ]);
        $shop->servicePackages()->attach($pkg->id);

        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'product_group_key' => 'iphone-13-oled-display',
            'sku' => 'SP-PERF-01',
            'title' => 'iPhone 13 OLED Display Assembly',
            'slug' => 'iphone-13-oled-display-' . Str::lower(Str::random(5)),
            'part_category' => 'Display & Touch',
            'brand' => 'Apple',
            'compatible_model' => 'iPhone 13',
            'condition_label' => 'Brand New',
            'base_price' => 4500.00,
            'regular_price' => 5200.00,
            'stock_quantity' => 10,
            'image_url' => '/images/spare-parts/clean/mobile-display-assembly.webp',
            'is_active' => true,
        ]);

        foreach (['/', '/shops', '/packages/catalog', '/spare-parts'] as $uri) {
            $resp = $this->get($uri)->assertStatus(200);
            $html = $resp->getContent();
            $this->assertStringNotContainsString('data:image/png;base64,', $html, "{$uri} must not inline base64 PNG logos");
            $this->assertStringNotContainsString('data:image/jpeg;base64,', $html, "{$uri} must not inline base64 JPEG logos");
        }

        // Verify externalized proxy URL is referenced on shops/home and R4 visual markers remain intact
        $shopsHtml = $this->get('/shops')->assertStatus(200)->getContent();
        $this->assertStringContainsString("/media/shops/{$shop->id}/logo", $shopsHtml);
        $this->assertStringContainsString('compiled.css', $shopsHtml);

        // Spare parts listing with legacy external laptopbd.net URL must fall back locally (no ORB-blocked hotlink emitted)
        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'product_group_key' => 'lenovo-00hw003-battery',
            'sku' => 'SP-ORB-01',
            'title' => 'Lenovo ThinkPad 00HW003 Battery',
            'slug' => 'lenovo-00hw003-battery-' . Str::lower(Str::random(5)),
            'part_category' => 'Laptop Battery',
            'brand' => 'Lenovo',
            'compatible_model' => 'ThinkPad X1 Carbon',
            'condition_label' => 'Brand New',
            'base_price' => 3200.00,
            'regular_price' => 3600.00,
            'stock_quantity' => 6,
            'image_url' => 'https://laptopbd.net/wp-content/uploads/2025/11/LENOVO-00HW003.png',
            'is_active' => true,
        ]);

        $partsHtml = $this->get('/spare-parts')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('laptopbd.net', $partsHtml, '/spare-parts must not emit ORB-blocked laptopbd.net URLs');
    }

    /** @test */
    public function search_suggest_shop_search_and_smart_search_return_structured_results()
    {
        [, $profile, $shop] = $this->createApprovedShopFixture('Dhaka Apple Care', 'Dhaka');

        $pkg = ServicePackage::create([
            'title' => 'Galaxy S23 Screen Replacement Package',
            'device_category' => 'Mobile Phone',
            'description' => 'OLED screen calibration & repair',
            'fixed_price' => 4200.00,
            'estimated_hours' => 2,
            'is_active' => true,
        ]);
        $shop->servicePackages()->attach($pkg->id);

        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'product_group_key' => 'iphone-14-oled-display',
            'sku' => 'SP-SRCH-01',
            'title' => 'iPhone 14 Pro OLED Display',
            'slug' => 'iphone-14-pro-oled-' . Str::lower(Str::random(5)),
            'part_category' => 'Display & Touch',
            'brand' => 'Apple',
            'compatible_model' => 'iPhone 14 Pro',
            'condition_label' => 'Brand New',
            'base_price' => 6200.00,
            'regular_price' => 7000.00,
            'stock_quantity' => 8,
            'image_url' => '/images/spare-parts/clean/mobile-display-assembly.webp',
            'is_active' => true,
        ]);

        // 1. /api/search/suggest?q=iphone
        $suggestResp = $this->getJson('/api/search/suggest?q=iphone')->assertStatus(200);
        $suggestResp->assertJsonStructure([
            'query',
            'primary_section',
            'packages',
            'categories',
            'parts',
            'shops',
        ]);
        $this->assertSame('iphone', $suggestResp->json('query'));
        $this->assertNotEmpty($suggestResp->json('parts'));

        // 2. /api/shops/search?q=dhaka
        $shopSearchResp = $this->getJson('/api/shops/search?q=dhaka')->assertStatus(200);
        $shopSearchResp->assertJson(['success' => true]);
        $this->assertNotEmpty($shopSearchResp->json('data.data'));

        // 3. /search?q=iphone
        $smartResp = $this->get('/search?q=iphone');
        $smartResp->assertStatus(302);
        $location = (string) $smartResp->headers->get('Location');
        $this->assertStringContainsString('/spare-parts', $location);
        $this->assertStringContainsString('q=iphone', $location);
    }

    /** @test */
    public function admin_vendor_catalog_and_customer_routes_use_batched_queries_without_linear_n_plus_one_explosion()
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('customer');
        $riderUser = $this->createUser('delivery_agent');
        $agent = DeliveryAgent::create([
            'user_id' => $riderUser->id,
            'applicant_name' => 'Perf Rider',
            'applicant_phone' => $riderUser->phone,
            'personal_email' => 'perf-rider@gmail.com',
            'company_email' => 'perf.rider@meramotbd.com',
            'nid_number' => '1991556677',
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DL-PERF-1',
            'registration_status' => 'APPROVED',
            'status' => 'AVAILABLE',
            'is_active' => true,
        ]);

        // Seed 6 shops with ledgers & payouts first, measure /admin/payouts/manage query count,
        // then add 10 more shops (total 16) and assert query count stays bounded & nearly constant.
        $shops = [];
        for ($i = 0; $i < 6; $i++) {
            [, , $shop] = $this->createApprovedShopFixture("BatchShop{$i}", 'Dhaka');
            $this->seedShopLedgerAndPayout($shop, $customer, 1000.00 + $i * 50);
            $shops[] = $shop;
        }

        $payoutQueriesAt6 = $this->countQueriesFor(function () use ($admin) {
            $this->actingAs($admin)->get('/admin/payouts/manage')->assertStatus(200);
        });

        for ($i = 6; $i < 16; $i++) {
            [, , $shop] = $this->createApprovedShopFixture("BatchShop{$i}", 'Dhaka');
            $this->seedShopLedgerAndPayout($shop, $customer, 1000.00 + $i * 50);
            $shops[] = $shop;
        }

        $payoutQueriesAt16 = $this->countQueriesFor(function () use ($admin) {
            $this->actingAs($admin)->get('/admin/payouts/manage')->assertStatus(200);
        });

        $this->assertLessThanOrEqual(
            $payoutQueriesAt6 + 5,
            $payoutQueriesAt16,
            "/admin/payouts/manage must use batched GROUP BY queries (6 shops: {$payoutQueriesAt6}, 16 shops: {$payoutQueriesAt16})"
        );
        $this->assertLessThanOrEqual(45, $payoutQueriesAt16);

        $finOverviewQueries = $this->countQueriesFor(function () use ($admin) {
            $this->actingAs($admin)->get('/admin/financial-overview')->assertStatus(200);
        });
        $this->assertLessThanOrEqual(45, $finOverviewQueries);

        $adminDashQueries = $this->countQueriesFor(function () use ($admin) {
            $this->actingAs($admin)->get('/admin')->assertStatus(200);
        });
        $this->assertLessThanOrEqual(60, $adminDashQueries);

        // Vendor dashboard sanity (bounded total queries + no vendor_profiles/repair_shops N+1 explosion)
        $firstVendorProfile = $shops[0]->vendorProfile;
        $firstVendorUser = $firstVendorProfile->user;
        for ($b = 0; $b < 4; $b++) {
            $branchShop = RepairShop::create([
                'vendor_profile_id' => $firstVendorProfile->id,
                'name' => "BranchHub {$b}",
                'slug' => "branch-hub-{$b}-" . Str::lower(Str::random(4)),
                'city' => 'Dhaka',
                'area' => 'Banani',
                'address' => "Road {$b}, Banani, Dhaka",
                'phone' => $firstVendorUser->phone,
                'email' => $firstVendorUser->email,
                'categories' => ['Mobile Phone', 'COURIER_PICKUP', 'IN_SHOP_REPAIR'],
                'specialties' => ['Screen Replacement'],
                'is_branch' => true,
                'branch_name' => "Branch {$b}",
                'supports_pickup' => true,
                'supports_onsite_repair' => true,
                'rating' => 4.7,
                'is_active' => true,
                'is_public' => true,
                'setup_complete' => true,
            ]);
            SparePartListing::create([
                'shop_id' => $branchShop->id,
                'vendor_profile_id' => $firstVendorProfile->id,
                'product_group_key' => "branch-part-{$b}",
                'sku' => "SP-BR-{$b}",
                'title' => "iPhone Battery Pack {$b}",
                'slug' => "iphone-battery-pack-{$b}-" . Str::lower(Str::random(4)),
                'part_category' => 'Battery',
                'brand' => 'Apple',
                'compatible_model' => 'iPhone 13',
                'condition_label' => 'Brand New',
                'base_price' => 2100.00,
                'regular_price' => 2400.00,
                'stock_quantity' => 5,
                'image_url' => '/images/spare-parts/clean/mobile-battery-cell.webp',
                'is_active' => true,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($firstVendorUser)->get('/vendor/dashboard')->assertStatus(200);
        $vendorQueryLog = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();

        $this->assertLessThanOrEqual(140, count($vendorQueryLog));
        $profileQueries = collect($vendorQueryLog)->filter(fn ($q) => str_contains((string) ($q['query'] ?? ''), '"vendor_profiles"'))->count();
        $shopQueries = collect($vendorQueryLog)->filter(fn ($q) => str_contains((string) ($q['query'] ?? ''), '"repair_shops"'))->count();
        $this->assertLessThanOrEqual(6, $profileQueries, '/vendor/dashboard must not N+1 query vendor_profiles across branches/parts');
        $this->assertLessThanOrEqual(12, $shopQueries, '/vendor/dashboard must not N+1 query repair_shops across branches/parts');

        // Packages catalog with 15 packages attached to shops (previously 180+ N+1 queries)
        for ($p = 0; $p < 15; $p++) {
            $pkg = ServicePackage::create([
                'title' => "Batched Service Package {$p}",
                'device_category' => 'Mobile Phone',
                'description' => 'Standard repair package',
                'fixed_price' => 1200 + ($p * 100),
                'estimated_hours' => 2,
                'is_active' => true,
            ]);
            $shops[$p % count($shops)]->servicePackages()->attach($pkg->id);
        }

        $catalogQueries = $this->countQueriesFor(function () {
            $this->get('/packages/catalog')->assertStatus(200);
        });
        $this->assertLessThanOrEqual(45, $catalogQueries);

        // Customer /requests hub with 10 repair requests + delivery jobs (previously N+1 delivery_jobs)
        for ($r = 0; $r < 10; $r++) {
            $req = RepairRequest::create([
                'customer_id' => $customer->id,
                'requested_shop_id' => $shops[$r % count($shops)]->id,
                'title' => "Customer Order {$r}",
                'device_type' => 'Mobile Phone',
                'brand' => 'Apple',
                'model_name' => 'iPhone 13',
                'issue_description' => 'Battery replacement',
                'mode' => 'DIRECT_REPAIR',
                'status' => 'IN_TRANSIT',
                'pickup_address' => 'Banani, Dhaka',
                'contact_phone' => $customer->phone,
            ]);
            DeliveryJob::create([
                'repair_request_id' => $req->id,
                'delivery_agent_id' => $agent->id,
                'direction' => 'TO_SHOP',
                'type' => 'REGULAR',
                'status' => 'IN_TRANSIT',
                'pickup_address' => 'Banani, Dhaka',
                'dropoff_address' => 'Shop Hub',
            ]);
        }

        $requestsQueries = $this->countQueriesFor(function () use ($customer) {
            $this->actingAs($customer)->get('/requests')->assertStatus(200);
        });
        $this->assertLessThanOrEqual(60, $requestsQueries);
    }

    /** @test */
    public function externalized_shell_assets_cache_immutably_html_stays_lean_and_route_cache_succeeds()
    {
        foreach ([
            '/styles/app-shell.css?v=1' => 'text/css',
            '/js/app-shell.js?v=1' => 'javascript',
            '/js/i18n-bn.js?v=1' => 'javascript',
        ] as $assetUri => $expectedType) {
            $resp = $this->get($assetUri)->assertStatus(200);
            $this->assertStringContainsString($expectedType, strtolower((string) $resp->headers->get('Content-Type')));
            $etag = (string) $resp->headers->get('ETag');
            $this->assertNotEmpty($etag, "Missing ETag on {$assetUri}");
            $cacheControl = strtolower((string) $resp->headers->get('Cache-Control'));
            $this->assertStringContainsString('public', $cacheControl);
            $this->assertStringContainsString('immutable', $cacheControl);

            $this->withHeaders(['If-None-Match' => $etag])
                ->get($assetUri)
                ->assertStatus(304);
        }

        // Verify HTML payload caps after externalizing app-shell CSS/JS & on-demand parts tree
        $caps = [
            '/support' => 200 * 1024,
            '/' => 260 * 1024,
            '/spare-parts' => 320 * 1024,
            '/packages/catalog' => 360 * 1024,
        ];
        foreach ($caps as $uri => $maxBytes) {
            $html = $this->get($uri)->assertStatus(200)->getContent();
            $this->assertLessThan(
                $maxBytes,
                strlen($html),
                "{$uri} HTML payload (" . round(strlen($html) / 1024, 1) . ' KB) exceeded cap (' . round($maxBytes / 1024) . ' KB)'
            );
            $this->assertStringContainsString('/styles/app-shell.css', $html);
            $this->assertStringContainsString('/js/app-shell.js', $html);
            $this->assertStringContainsString('/js/i18n-bn.js', $html);
        }

        // Controller-backed healthz and about routes remain green & route:cache succeeds (no Closure routes)
        $this->getJson('/healthz')->assertStatus(200)->assertJson(['status' => 'ok']);
        $this->get('/about')->assertStatus(200)->assertSee('Meramot');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('route:cache'));
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('route:clear'));
    }

    /** @test */
    public function smart_search_prompts_second_closest_category_only_when_shared_and_redirects(): void
    {
        [, $profile, $shop] = $this->createApprovedShopFixture('Dhaka Apple Care', 'Dhaka');
        $shop->update([
            'specialties' => ['Apple & MacBook Repair', 'Samsung Display'],
        ]);

        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'product_group_key' => 'iphone-14-oled-display',
            'sku' => 'SP-SKU-99881',
            'title' => 'iPhone 14 Pro OLED Display',
            'slug' => 'iphone-14-pro-oled-alt-' . Str::lower(Str::random(5)),
            'part_category' => 'Display & Touch',
            'brand' => 'Apple',
            'compatible_model' => 'iPhone 14 Pro',
            'condition_label' => 'Brand New',
            'base_price' => 6200.00,
            'regular_price' => 7000.00,
            'stock_quantity' => 8,
            'image_url' => '/images/spare-parts/clean/mobile-display-assembly.webp',
            'is_active' => true,
        ]);

        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'product_group_key' => 'samsung-s23-battery',
            'sku' => 'SP-SAM-101',
            'title' => 'Samsung Galaxy S23 Battery',
            'slug' => 'samsung-s23-battery-alt-' . Str::lower(Str::random(5)),
            'part_category' => 'Battery',
            'brand' => 'Samsung',
            'compatible_model' => 'Galaxy S23',
            'condition_label' => 'Brand New',
            'base_price' => 2400.00,
            'regular_price' => 2800.00,
            'stock_quantity' => 10,
            'image_url' => '/images/spare-parts/clean/mobile-battery.webp',
            'is_active' => true,
        ]);

        // 1. /search?q=Iphone redirects to /spare-parts and prompts "Did you mean to search for a shop?"
        $iphoneSmart = $this->get('/search?q=Iphone')->assertStatus(302);
        $iphoneParts = $this->get((string) $iphoneSmart->headers->get('Location'))->assertStatus(200);
        $iphoneParts->assertSee('data-search-alt-prompt', false);
        $iphoneParts->assertSee('data-alt-section="shops"', false);
        $iphoneParts->assertSee('Did you mean to search for a repair shop?');
        $iphoneParts->assertSee('Search repair shops');
        $iphoneParts->assertSee(route('shops.index', ['q' => 'Iphone']), false);

        // Following that link redirects straight to /shops with matching shop
        $shopsFromPrompt = $this->get(route('shops.index', ['q' => 'Iphone']))->assertStatus(200);
        $shopsFromPrompt->assertSee('Dhaka Apple Care');

        // 2. /shops?q=Samsung prompts spare parts (shared phrase)
        $samsungShops = $this->get('/shops?q=Samsung')->assertStatus(200);
        $samsungShops->assertSee('data-search-alt-prompt', false);
        $samsungShops->assertSee('data-alt-section="spare-parts"', false);
        $samsungShops->assertSee('Did you mean to search for spare parts?');
        $samsungShops->assertSee(route('spare-parts.index', ['q' => 'Samsung']), false);

        // 3. Unique shop name shows NO alternate-category prompt
        $uniqueShopResp = $this->get('/shops?q=' . urlencode('Dhaka Apple Care'))->assertStatus(200);
        $uniqueShopResp->assertDontSee('data-search-alt-prompt', false);

        // 4. Unique spare part SKU shows NO alternate-category prompt
        $uniqueSkuResp = $this->get('/spare-parts?q=SP-SKU-99881')->assertStatus(200);
        $uniqueSkuResp->assertDontSee('data-search-alt-prompt', false);
    }

    /** @test */
    public function lighthouse_seo_accessibility_and_logo_resize_improvements_are_active()
    {
        // 1. Valid robots.txt served as plain text (never HTML fallback)
        $robots = $this->get('/robots.txt')->assertStatus(200);
        $this->assertStringContainsString('text/plain', strtolower((string) $robots->headers->get('Content-Type')));
        $this->assertStringContainsString('User-agent: *', $robots->getContent());
        $this->assertStringNotContainsString('<!DOCTYPE', $robots->getContent());

        // 2. Homepage SEO, pinned Alpine, sized footer logo & heading hierarchy (no footer <h5>)
        $home = $this->get('/')->assertStatus(200);
        $html = $home->getContent();
        $this->assertStringContainsString('<meta name="description"', $html);
        $this->assertStringContainsString('alpinejs@3.14.9/dist/cdn.min.js', $html);
        $this->assertStringContainsString('width="74" height="40"', $html);
        $this->assertStringContainsString('width="36" height="36"', $html);
        $this->assertStringNotContainsString('<h5 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]"', $html);
        $this->assertStringContainsString('<source srcset="/images/meramot-logo.webp" type="image/webp">', $html);
        $this->assertStringContainsString('/images/meramot.svg', $html);
        $this->assertStringContainsString('aria-label="Mistri AI Repair Assistant"', $html);
        $this->assertStringContainsString('window.meramotEnsureBnFont', $html);
        $this->assertStringNotContainsString('Hind+Siliguri', preg_replace('/window\.meramotEnsureBnFont\s*=\s*function[\s\S]*?\};/', '', $html));
        $appShellSrc = (string) file_get_contents(base_path('../frontend/js/app-shell.js'));
        $this->assertStringNotContainsString('Idle warm-prefetch', $appShellSrc);

        // 3. Shop logo media proxy supports optional ?w=128 with immutable caching headers
        [, , $shop] = $this->createApprovedShopFixture(
            'Resized Logo Hub',
            'Dhaka',
            'data:image/png;base64,' . self::ONE_BY_ONE_PNG_BASE64
        );
        $resizedResp = $this->get("/media/shops/{$shop->id}/logo?v=abc123&w=128")->assertStatus(200);
        $this->assertStringStartsWith('image/', strtolower((string) $resizedResp->headers->get('Content-Type')));
        $cc = strtolower((string) $resizedResp->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=31536000', $cc);
        $this->assertStringContainsString('immutable', $cc);
        $this->assertNotEmpty($resizedResp->headers->get('ETag'));
    }
}
