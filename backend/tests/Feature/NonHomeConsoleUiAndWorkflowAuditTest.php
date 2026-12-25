<?php

namespace Tests\Feature;

use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\Invoice;
use App\Models\IssuedWarranty;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\SparePartListing;
use App\Models\SparePartWarranty;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NonHomeConsoleUiAndWorkflowAuditTest extends TestCase
{
    use RefreshDatabase;

    private const BKASH_GATEWAY_SHA256 = '4da52b4c4dadb75f9c063f54f06ec6ee387903da925734f93a5cfab0f8a54888';

    private const FORBIDDEN_META_COPY = [
        'Live Estimates',
        'Live Listings',
        'Gemini Hydrogen',
        'Match with AI',
        'Direct real-time coordination',
    ];

    private function makeUser(string $role, string $email, array $extra = []): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill(array_merge([
            'name' => ucfirst($role) . ' Audit User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'phone' => '01712345678',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ], $extra))->save());
    }

    private function stripNonVisibleMarkup(string $html): string
    {
        $stripped = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html) ?? $html;
        $stripped = preg_replace('/<!--.*?-->/s', '', $stripped) ?? $stripped;
        $stripped = preg_replace('/\sx-(?:data|init)="[^"]*"/is', '', $stripped) ?? $stripped;
        return preg_replace("/\\sx-(?:data|init)='[^']*'/is", '', $stripped) ?? $stripped;
    }

    private function assertCleanNonHomeCopyAndAssets(string $html, string $context, bool $requireTileOrBtn = true): void
    {
        $this->assertStringContainsString('compiled.css', $html, "Missing compiled.css on {$context}");
        $this->assertStringContainsString('/js/console-motion.js', $html, "Missing console-motion.js on {$context}");

        if ($requireTileOrBtn) {
            $mainBody = preg_match('#<main\b[^>]*>(.*)</main>#is', $html, $mainMatch)
                ? $mainMatch[1]
                : $html;
            $hasConsoleUi = str_contains($mainBody, 'meramot-console-tile')
                || str_contains($mainBody, 'meramot-shop-tile')
                || str_contains($mainBody, 'meramot-btn-primary')
                || str_contains($mainBody, 'meramot-btn-secondary');
            $this->assertTrue($hasConsoleUi, "Missing console tile or console button class inside <main> on {$context}");
        }

        $visible = $this->stripNonVisibleMarkup($html);
        foreach (self::FORBIDDEN_META_COPY as $phrase) {
            $this->assertStringNotContainsString(
                $phrase,
                $visible,
                "Forbidden meta copy '{$phrase}' found on {$context}"
            );
        }

        // Dev Mode is OFF: ensure no un-gated academic/sprint/feature attribution leaks
        $this->assertDoesNotMatchRegularExpression('/\bFeature\s+R\d+\b/i', $visible, "Un-gated Feature R* string leaked on {$context}");
        $this->assertDoesNotMatchRegularExpression('/\bSprint\s+[1-4]\b/i', $visible, "Un-gated Sprint * string leaked on {$context}");
        $this->assertStringNotContainsString('CSE 470', $visible, "Un-gated CSE 470 string leaked on {$context}");
        $this->assertStringNotContainsString('Assigned to:', $visible, "Un-gated Assigned to: string leaked on {$context}");
    }

    private function seedEcosystem(): array
    {
        $customer = $this->makeUser('customer', 'audit.customer@example.org');
        $vendorUser = $this->makeUser('vendor', 'audit.vendor@example.org');
        $riderUser = $this->makeUser('delivery_agent', 'audit.rider@example.org');
        $admin = $this->makeUser('admin', 'audit.admin@example.org');

        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => '01711223344',
            'shop_name' => 'Audit Precision Lab',
            'brand_name' => 'Audit Precision Lab',
            'canonical_brand_name' => 'Audit Precision Lab',
            'business_license_no' => 'TRAD/DNCC/998877',
            'nid_number' => '1995112233445',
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
            'spare_parts' => true,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => 'Audit Precision Lab',
            'slug' => 'audit-precision-lab-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'categories' => ['Laptop', 'Phone', 'IN_SHOP_REPAIR', 'COURIER_PICKUP', 'SPARE_PARTS'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'is_active' => true,
            'is_public' => true,
        ]);

        $package = ServicePackage::create([
            'title' => 'Laptop Thermal Repaste & Fan Service',
            'slug' => 'laptop-thermal-repaste-' . uniqid(),
            'device_category' => 'Laptop',
            'fixed_price' => 1400,
            'estimated_minutes' => 60,
            'is_active' => true,
        ]);
        $shop->servicePackages()->attach($package->id);

        $part = SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => 'audit-oled-panel-' . uniqid(),
            'product_group_key' => 'audit-oled-panel',
            'title' => 'Audit OLED Display Replacement Panel',
            'part_category' => 'Display & Touch',
            'brand' => 'Apple',
            'base_price' => 6500,
            'assembly_fee' => 400,
            'stock_quantity' => 12,
            'warranty_days' => 90,
            'is_active' => true,
        ]);

        $rider = DeliveryAgent::create([
            'user_id' => $riderUser->id,
            'applicant_name' => $riderUser->name,
            'applicant_phone' => '01799887766',
            'personal_email' => $riderUser->email,
            'company_email' => 'audit.rider@meramot.demo',
            'nid_number' => '1998123456789',
            'license_number' => 'DL-DHK-9911',
            'vehicle_type' => 'MOTORCYCLE',
            'registration_status' => 'APPROVED',
            'status' => 'AVAILABLE',
            'is_active' => true,
        ]);

        $openRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'MARKETPLACE',
            'title' => 'MacBook Pro Logic Diagnostics',
            'description' => 'Intermittent USB-C power delivery drop under load.',
            'problem' => 'USB-C charging port intermittent power loss',
            'device_type' => 'Laptop',
            'brand' => 'Apple',
            'model_name' => 'MacBook Pro 14',
            'mode' => 'CHECKUP_AND_REPAIR',
            'status' => RepairRequest::STATUS_BIDDING,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'contact_phone' => '01712345678',
            'preferred_pickup' => true,
            'preferred_service_type' => 'courier',
        ]);

        $completedRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'requested_shop_id' => $shop->id,
            'title' => 'Audit OLED Display Replacement Panel',
            'description' => 'Paid completed repair with invoice and active warranty.',
            'problem' => 'Cracked OLED glass assembly',
            'device_type' => 'Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 14',
            'mode' => 'DIRECT_REPAIR',
            'status' => RepairRequest::STATUS_COMPLETED,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'contact_phone' => '01712345678',
            'preferred_pickup' => true,
            'preferred_service_type' => 'courier',
            'quoted_final_amount' => 7050.00,
        ]);

        $repairJob = RepairJob::create([
            'repair_request_id' => $completedRequest->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'parts_cost' => 6500.00,
            'labor_cost' => 400.00,
            'has_warranty' => true,
            'warranty_days' => 90,
            'final_quoted_amount' => 6900.00,
            'completed_at' => now(),
        ]);

        $invoice = Invoice::create([
            'repair_request_id' => $completedRequest->id,
            'repair_job_id' => $repairJob->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-AUDIT-' . uniqid(),
            'subtotal_amount' => 6900.00,
            'delivery_amount' => 150.00,
            'discount_amount' => 0.00,
            'commission_amount' => 345.00,
            'total_amount' => 7050.00,
            'issued_at' => now(),
            'paid_at' => now(),
        ]);

        $warranty = IssuedWarranty::create([
            'repair_request_id' => $completedRequest->id,
            'customer_id' => $customer->id,
            'shop_id' => $shop->id,
            'line_key' => 'job:' . $repairJob->id,
            'item_title' => 'Audit OLED Display Replacement Panel',
            'item_type' => 'SPARE_PART',
            'quantity' => 1,
            'unit_price' => 6500.00,
            'coverage_type' => SparePartWarranty::COVERAGE_FULL_PROTECTION,
            'duration_days' => 90,
            'starts_at' => now()->subDays(2),
            'expires_at' => now()->addDays(88),
            'status' => IssuedWarranty::STATUS_ACTIVE,
        ]);

        $deliveryJob = DeliveryJob::create([
            'repair_job_id' => $repairJob->id,
            'repair_request_id' => $completedRequest->id,
            'delivery_agent_id' => $rider->id,
            'direction' => 'TO_CUSTOMER',
            'type' => 'REGULAR',
            'status' => 'DISPATCHED',
            'partner_name' => 'Meramot Rider Fleet',
            'tracking_code' => 'MRM-AUD-' . uniqid(),
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'dropoff_address' => 'Road 12, Dhanmondi, Dhaka',
            'fee' => 150.00,
        ]);

        return compact(
            'customer',
            'vendorUser',
            'riderUser',
            'admin',
            'profile',
            'shop',
            'package',
            'part',
            'rider',
            'openRequest',
            'completedRequest',
            'repairJob',
            'invoice',
            'warranty',
            'deliveryJob'
        );
    }

    /** @test */
    public function all_nine_non_home_page_groups_render_with_console_ui_and_clean_copy(): void
    {
        $s = $this->seedEcosystem();

        // Populate cart so /cart and /cart/checkout both render full checkout UI
        $this->post('/cart/add', [
            'package_id' => $s['package']->id,
            'shop_id' => $s['shop']->id,
            'quantity' => 1,
        ])->assertRedirect();

        // Group 1 (Public Storefront, Cart, Checkout, Legal)
        $guestRoutes = [
            '/shops',
            '/shops/' . $s['shop']->slug,
            '/spare-parts',
            '/spare-parts/' . $s['part']->slug,
            '/packages/catalog',
            '/cart',
            '/cart/checkout',
            '/about',
            '/privacy',
            '/terms',
            '/coming-soon',
            // Group 3 (Mistri AI - Guest)
            '/ai-consultant/chat',
            // Group 4 (Support - Guest)
            '/support',
            // Group 6 (Rider Public Auth/Register)
            '/delivery/login',
            '/delivery-agent/register',
            // Group 8 (Auth - Guest)
            '/login',
            '/register',
            '/login?forgot=1',
        ];

        foreach ($guestRoutes as $uri) {
            $resp = $this->get($uri);
            $this->assertSame(200, $resp->status(), "Expected 200 on guest:{$uri}, got {$resp->status()} -> " . $resp->headers->get('Location'));
            $this->assertCleanNonHomeCopyAndAssets($resp->getContent(), "guest:{$uri}");
        }

        // Group 1 Checkout Payment + Group 2 Customer Orders/Tracking/Reviews/Invoices + Group 3/4/8 Customer
        $customerRoutes = [
            '/checkout/payment/' . $s['completedRequest']->id,
            '/requests/create',
            '/requests',
            '/requests/' . $s['completedRequest']->id . '/track',
            '/invoices/' . $s['invoice']->id,
            '/reviews/create/' . $s['shop']->id,
            '/tracking/' . $s['deliveryJob']->id,
            '/ai-consultant/chat',
            '/profile',
            '/notifications',
            '/support',
            '/verify-email-otp',
        ];

        foreach ($customerRoutes as $uri) {
            $resp = $this->actingAs($s['customer'])->get($uri);
            $this->assertSame(200, $resp->status(), "Expected 200 on customer:{$uri}, got {$resp->status()} -> " . $resp->headers->get('Location'));
            $this->assertCleanNonHomeCopyAndAssets($resp->getContent(), "customer:{$uri}");
        }

        // Group 5 (Vendor Portal)
        $vendorRoutes = [
            '/vendor/dashboard',
            '/vendor/bidding-board',
            '/vendor/request-details/' . $s['openRequest']->id,
            '/vendor/reviews',
            '/vendor/alert-settings',
            '/vendor/onboarding',
            '/vendor/setup-shop',
            '/vendor/status',
        ];
        foreach ($vendorRoutes as $uri) {
            $resp = $this->actingAs($s['vendorUser'])->get($uri);
            $this->assertSame(200, $resp->status(), "Expected 200 on vendor:{$uri}, got {$resp->status()} -> " . $resp->headers->get('Location'));
            $this->assertCleanNonHomeCopyAndAssets($resp->getContent(), "vendor:{$uri}");
        }

        // Logout vendor before testing guest /vendor/apply
        $this->post('/logout');
        $guestApplyResp = $this->get('/vendor/apply');
        $this->assertSame(200, $guestApplyResp->status(), "Expected 200 on guest:/vendor/apply, got {$guestApplyResp->status()} -> " . $guestApplyResp->headers->get('Location'));
        $this->assertCleanNonHomeCopyAndAssets($guestApplyResp->getContent(), 'guest:/vendor/apply');

        // Group 6 (Rider / Delivery Portal + Rider Support Chat)
        $riderRoutes = [
            '/delivery',
            '/delivery/jobs-queue',
            '/delivery/earnings',
            '/delivery/map',
            '/delivery/profile',
            '/delivery/order/' . $s['deliveryJob']->id,
            '/support/rider-chat/' . $s['rider']->id,
        ];
        foreach ($riderRoutes as $uri) {
            $resp = $this->actingAs($s['riderUser'])->get($uri);
            $this->assertSame(200, $resp->status(), "Expected 200 on rider:{$uri}, got {$resp->status()} -> " . $resp->headers->get('Location'));
            $this->assertCleanNonHomeCopyAndAssets($resp->getContent(), "rider:{$uri}");
        }

        // Group 7 (Admin Console)
        $adminRoutes = [
            '/admin',
            '/admin/vendors/pending',
            '/admin/delivery-agents/pending',
            '/admin/financial-overview',
            '/admin/payouts/manage',
            '/admin/moderation',
            '/admin/warranties',
            '/admin/vouchers',
            '/admin/audit-logs',
        ];
        foreach ($adminRoutes as $uri) {
            $resp = $this->actingAs($s['admin'])->get($uri);
            $this->assertSame(200, $resp->status(), "Expected 200 on admin:{$uri}, got {$resp->status()} -> " . $resp->headers->get('Location'));
            $this->assertCleanNonHomeCopyAndAssets($resp->getContent(), "admin:{$uri}");
        }

        // Group 9 (Dev/Sandbox gating - 403 for non-admin without DEV_MODE_ACCESS_KEY)
        config(['app.dev_mode_access_key' => 'audit_secret_dev_key_12345']);
        foreach ([$s['customer'], $s['vendorUser'], $s['riderUser']] as $nonAdmin) {
            $this->actingAs($nonAdmin)->postJson('/dev/sandbox-demo/toggle', ['enabled' => true])->assertStatus(403);
            $this->actingAs($nonAdmin)->getJson('/dev/sandbox-demo/otps')->assertStatus(403);
            $this->actingAs($nonAdmin)->get('/dev/sandbox-demo/inbox')->assertStatus(403);
        }
    }

    /** @test */
    public function zero_inline_return_confirm_dialogs_remain_outside_excluded_views(): void
    {
        $viewsRoot = realpath(base_path('../frontend/views'));
        $this->assertNotFalse($viewsRoot);

        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($viewsRoot, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $normalized = str_replace('\\', '/', $file->getPathname());
            if (
                str_ends_with($normalized, '/checkout/bkash-gateway.blade.php')
                || str_ends_with($normalized, '/home.blade.php')
            ) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());
            if (preg_match('/onsubmit\s*=\s*["\']\s*return\s+confirm\s*\(/i', $contents)) {
                $offenders[] = $normalized;
            }
        }

        $this->assertSame([], $offenders, 'Blocking onsubmit="return confirm(" found in: ' . implode(', ', $offenders));
    }

    /** @test */
    public function route_aliases_resolve_cleanly_with_expected_auth_gates(): void
    {
        $customer = $this->makeUser('customer', 'alias.customer@example.org');
        $vendor = $this->makeUser('vendor', 'alias.vendor@example.org');

        // Guest checks first (before actingAs persists session auth across requests)
        $this->get('/disputes')->assertRedirect('/support');
        $this->get('/warranties')->assertRedirect('/login');
        $this->get('/vendor/payouts')->assertRedirect('/login');
        $this->get('/vendor/pro')->assertRedirect('/login');

        // Authenticated checks
        $this->actingAs($customer)->get('/warranties')->assertRedirect('/requests?filter=WARRANTY');
        $this->actingAs($vendor)->get('/vendor/payouts')->assertRedirect('/vendor/dashboard?tab=payouts');
        $this->actingAs($vendor)->get('/vendor/pro')->assertRedirect('/vendor/alert-settings');
    }

    /** @test */
    public function newly_wired_cross_links_drawer_parity_and_layout_invariants_hold(): void
    {
        $s = $this->seedEcosystem();

        // 1. Customer mobile drawer parity links in layouts/app.blade.php
        $custHtml = $this->actingAs($s['customer'])->get('/requests')->assertOk()->getContent();
        $this->assertStringContainsString('Active Warranties', $custHtml);
        $this->assertStringContainsString('Support &amp; Disputes', $custHtml);
        $this->assertStringContainsString('Notifications', $custHtml);
        // requests/index.blade.php invoice & dispute shortcuts
        $this->assertStringContainsString(route('requests.invoice', $s['completedRequest']->id), $custHtml);
        $this->assertStringContainsString('/support?order_id=' . $s['completedRequest']->id, $custHtml);

        // 2. Vendor drawer parity links (Customer Reviews, Alert & SMS Settings, Earnings & Payouts)
        $vendorHtml = $this->actingAs($s['vendorUser'])->get('/vendor/bidding-board')->assertOk()->getContent();
        $this->assertStringContainsString('Customer Reviews', $vendorHtml);
        $this->assertStringContainsString('Alert &amp; SMS Settings', $vendorHtml);
        $this->assertStringContainsString('/vendor/dashboard?tab=payouts', $vendorHtml);

        // 3. Admin drawer parity links + balancing mobile header spacer + 6-module grid
        $adminHtml = $this->actingAs($s['admin'])->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('Warranties', $adminHtml);
        $this->assertStringContainsString('Featured Vouchers', $adminHtml);
        $this->assertStringContainsString('h-[43px] w-[43px] shrink-0 md:hidden', $adminHtml);
        $this->assertStringContainsString('Warranty Arbitration', $adminHtml);
        $this->assertStringContainsString('Rider Dispatch Queue', $adminHtml);
        $this->assertStringContainsString('Vendor Payout Settlements', $adminHtml);
        $this->assertStringContainsString('Content Moderation', $adminHtml);
        $this->assertStringContainsString('Security Audit Monitor', $adminHtml);

        // 4. Rider balancing header spacer on app.blade.php pages (e.g. /support)
        $riderSupportHtml = $this->actingAs($s['riderUser'])->get('/support')->assertOk()->getContent();
        $this->assertStringContainsString('h-[43px] w-[43px] shrink-0 md:hidden', $riderSupportHtml);

        // 5. invoices/show.blade.php warranty claim & support links
        $invoiceHtml = $this->actingAs($s['customer'])->get('/invoices/' . $s['invoice']->id)->assertOk()->getContent();
        $this->assertStringContainsString(route('requests.track', $s['completedRequest']->id) . '#warranty-section', $invoiceHtml);
        $this->assertStringContainsString('Claim / Manage Warranty', $invoiceHtml);
        $this->assertStringContainsString('/support?order_id=' . $s['completedRequest']->id, $invoiceHtml);

        // 6. delivery/layout.blade.php support chat link, z-index hierarchy, data-confirm-delete modal, and earnings Job Queue link
        $earningsHtml = $this->actingAs($s['riderUser'])->get('/delivery/earnings')->assertOk()->getContent();
        $this->assertStringContainsString('/support/rider-chat/' . $s['rider']->id, $earningsHtml);
        $this->assertStringContainsString('Support Chat', $earningsHtml);
        $this->assertStringContainsString('/delivery/jobs-queue', $earningsHtml);
        $this->assertStringContainsString('Job Queue', $earningsHtml);
        $this->assertStringContainsString('z-[95] md:hidden', $earningsHtml);
        $this->assertStringContainsString('z-[105] bg-black/30', $earningsHtml);
        $this->assertStringContainsString('z-[110]', $earningsHtml);
        $this->assertStringContainsString('meramot-confirm-delete', $earningsHtml);
    }

    /** @test */
    public function modal_stacking_context_and_admin_confirm_attributes_are_clean(): void
    {
        $appLayout = (string) file_get_contents(base_path('../frontend/views/layouts/app.blade.php'));
        $this->assertSame(
            1,
            preg_match('/<main\b[^>]*id="meramot-main-content"[^>]*class="([^"]*)"/is', $appLayout, $mainTag),
            'Expected <main id="meramot-main-content" class="..."> in layouts/app.blade.php'
        );
        $this->assertDoesNotMatchRegularExpression('/(?:^|\s)z-0(?:\s|$)/', $mainTag[1], '<main id="meramot-main-content"> must not carry z-0.');

        foreach ([
            '../frontend/views/vendor/dashboard.blade.php',
            '../frontend/views/vendor/onboarding.blade.php',
            '../frontend/views/vendor/request-details.blade.php',
            '../frontend/views/admin/audit-logs.blade.php',
        ] as $relPath) {
            $contents = (string) file_get_contents(base_path($relPath));
            $this->assertStringNotContainsString('fixed inset-0 z-50', $contents, "Found fixed inset-0 z-50 modal trap in {$relPath}");
        }

        $verifyAgent = (string) file_get_contents(base_path('../frontend/views/admin/verify-agent.blade.php'));
        $this->assertStringContainsString('data-confirm-item="{{ $agent->applicant_name', $verifyAgent);
        $this->assertStringNotContainsString('$agent->name', $verifyAgent);
        $this->assertStringNotContainsString('$partner->name', $verifyAgent);

        $verifyVendor = (string) file_get_contents(base_path('../frontend/views/admin/verify-vendor.blade.php'));
        $this->assertStringContainsString('data-confirm-item="{{ $vendor->shop_name', $verifyVendor);
        $this->assertStringContainsString('$vendor->business_email', $verifyVendor);
        $this->assertStringNotContainsString('$vendor->shop?->name', $verifyVendor);
    }

    /** @test */
    public function protected_bkash_gateway_and_compiled_css_parity_remain_intact(): void
    {
        $bkashPath = base_path('../frontend/views/checkout/bkash-gateway.blade.php');
        $this->assertFileExists($bkashPath);
        $this->assertSame(
            self::BKASH_GATEWAY_SHA256,
            strtolower((string) hash_file('sha256', $bkashPath)),
            'frontend/views/checkout/bkash-gateway.blade.php SHA-256 changed.'
        );

        $compiledPath = base_path('../frontend/src/styles/compiled.css');
        $distPath = base_path('../frontend/public/dist/styles.css');
        $this->assertFileExists($compiledPath);
        $this->assertFileExists($distPath);
        $this->assertSame(
            strtolower((string) hash_file('sha256', $compiledPath)),
            strtolower((string) hash_file('sha256', $distPath)),
            'frontend/src/styles/compiled.css and frontend/public/dist/styles.css SHA-256 must match.'
        );
    }
}
