<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminLedgerController;
use App\Http\Controllers\PaymentGatewayController;
use App\Http\Controllers\SparePartController;
use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopReview;
use App\Models\User;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use App\Services\MultiChannelNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SecurityHardeningAuditTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = 'customer', array $overrides = []): User
    {
        $unique = Str::lower(Str::random(8));
        $user = new User();
        $user->forceFill(array_merge([
            'name' => ucfirst($role) . ' ' . $unique,
            'username' => $role . '_' . $unique,
            'email' => $role . '-' . $unique . '@example.org',
            'password' => Hash::make('StrongPass123!'),
            'role' => $role,
            'phone' => '017' . random_int(10000000, 99999999),
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ], $overrides));
        $user->save();

        return $user;
    }

    private function createVendorFixture(string $verificationStatus = 'approved', bool $withShop = true): array
    {
        $vendorUser = $this->createUser('vendor');
        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'alert_phone' => $vendorUser->phone,
            'shop_name' => 'Workshop ' . Str::random(5),
            'brand_name' => 'Workshop Brand',
            'business_license_no' => 'TRD-' . random_int(10000, 99999),
            'nid_number' => '1990' . random_int(100000, 999999),
            'verification_status' => $verificationStatus,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Mobile Phone'],
            'specialties' => ['Screen Replacement'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'commission_rate' => 8.0,
            'rating' => 4.7,
        ]);

        $shop = null;
        if ($withShop) {
            $shop = RepairShop::create([
                'vendor_profile_id' => $profile->id,
                'name' => $profile->shop_name,
                'slug' => Str::slug($profile->shop_name) . '-' . Str::lower(Str::random(5)),
                'city' => 'Dhaka',
                'area' => 'Banani',
                'address' => 'Road 11, Banani, Dhaka',
                'phone' => $vendorUser->phone,
                'email' => $vendorUser->email,
                'categories' => ['Mobile Phone'],
                'specialties' => ['Screen Replacement'],
                'supports_pickup' => true,
                'supports_onsite_repair' => true,
                'rating' => 4.7,
                'is_active' => $verificationStatus === 'approved',
                'is_public' => $verificationStatus === 'approved',
                'setup_complete' => true,
            ]);
        }

        return [$vendorUser, $profile, $shop];
    }

    private function createRepairOrderPaymentFixture(?User $customer = null): array
    {
        $customer = $customer ?? $this->createUser('customer');
        [$vendorUser, $vendorProfile, $shop] = $this->createVendorFixture('approved', true);

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'iPhone Screen Replacement',
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 13',
            'issue_description' => 'Display assembly replacement needed.',
            'mode' => 'DIRECT_REPAIR',
            'status' => 'WAITING_PAYMENT',
            'pickup_address' => 'House 10, Banani, Dhaka',
            'contact_phone' => $customer->phone,
            'quoted_final_amount' => 1500.00,
        ]);

        $subtotal = 1500.00;
        $commission = 120.00;
        $delivery = 100.00;
        $total = $subtotal + $commission + $delivery;

        $invoice = Invoice::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'ISSUED',
            'invoice_number' => 'INV-SEC-' . strtoupper(Str::random(6)),
            'subtotal_amount' => $subtotal,
            'delivery_amount' => $delivery,
            'discount_amount' => 0.00,
            'commission_amount' => $commission,
            'total_amount' => $total,
            'issued_at' => now(),
            'due_at' => now()->addDays(2),
        ]);

        $payment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $repairRequest->id,
            'invoice_id' => $invoice->id,
            'amount' => $total,
            'currency' => 'BDT',
            'payment_method' => 'SSLCOMMERZ',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-SEC-' . strtoupper(Str::random(8)),
            'gateway_response' => json_encode(['mode' => 'sandbox_init']),
        ]);

        return [$customer, $vendorUser, $vendorProfile, $shop, $repairRequest, $invoice, $payment];
    }

    private function createDeliveryAgentFixture(string $registrationStatus = 'APPROVED', bool $agentActive = true, bool $userActive = true): array
    {
        $unique = Str::lower(Str::random(6));
        $user = $this->createUser('delivery_agent', [
            'email' => "rider.{$unique}@meramotbd.com",
            'is_active' => $userActive,
            'status' => $userActive ? 'active' : 'suspended',
        ]);

        $agent = DeliveryAgent::create([
            'user_id' => $user->id,
            'applicant_name' => 'Rider ' . $unique,
            'applicant_phone' => $user->phone,
            'personal_email' => "personal.{$unique}@gmail.com",
            'company_email' => $user->email,
            'company_password_vault' => 'SecretVaultPass123!',
            'nid_number' => '1992' . random_int(100000, 999999),
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DL-' . random_int(10000, 99999),
            'registration_status' => $registrationStatus,
            'status' => $agentActive ? 'AVAILABLE' : 'SUSPENDED',
            'is_active' => $agentActive,
            'status_otp_code' => '654321',
            'status_otp_expires_at' => now()->addMinutes(5),
            'total_earnings' => 1200.00,
        ]);

        return [$user, $agent];
    }

    /* ========================================================================
     * SEC-01: Payment Success / IPN / Fail / Cancel Forgery Prevention
     * ======================================================================== */

    /** @test */
    public function sec01_unauthenticated_payment_success_and_ipn_forgery_are_rejected()
    {
        [$customer, , , , , $invoice, $payment] = $this->createRepairOrderPaymentFixture();
        $otherCustomer = $this->createUser('customer');

        // 1. Unauthenticated /payment/success with mode=sandbox_simulator must NOT mark PAID
        $this->get("/payment/success?tran_id={$payment->transaction_reference}&mode=sandbox_simulator");
        $this->assertEquals('PENDING', $payment->fresh()->status);
        $this->assertEquals('ISSUED', $invoice->fresh()->status);
        $this->assertEquals(0, FinancialLedger::where('payment_id', $payment->id)->count());

        // 2. Non-owner customer /payment/success must NOT mark PAID
        $this->actingAs($otherCustomer)
            ->get("/payment/success?tran_id={$payment->transaction_reference}&mode=sandbox_simulator");
        $this->assertEquals('PENDING', $payment->fresh()->status);
        Auth::logout();

        // 3. Unauthenticated /payment/ipn without valid HMAC in sandbox mode must NOT mark PAID
        $ipnSandboxResp = $this->postJson('/payment/ipn', [
            'tran_id' => $payment->transaction_reference,
            'status' => 'VALID',
            'mode' => 'sandbox_simulator',
        ]);
        $this->assertContains($ipnSandboxResp->status(), [401, 403, 422]);
        $this->assertEquals('PENDING', $payment->fresh()->status);

        // 4. Live SSLCommerz mode: missing val_id or mode=sandbox_simulator must be rejected
        config([
            'sslcommerz.apiCredentials.store_id' => 'meram69e94f4deeef1',
            'sslcommerz.apiCredentials.store_password' => 'meram69e94f4deeef1@ssl',
            'sslcommerz.force_live_in_tests' => true,
        ]);

        $this->get("/payment/success?tran_id={$payment->transaction_reference}&mode=sandbox_simulator");
        $this->assertEquals('PENDING', $payment->fresh()->status);

        $liveIpnResp = $this->postJson('/payment/ipn', [
            'tran_id' => $payment->transaction_reference,
            'status' => 'VALID',
        ]);
        $this->assertContains($liveIpnResp->status(), [401, 403, 422]);
        $this->assertEquals('PENDING', $payment->fresh()->status);

        // 5. Unauthenticated / non-owner /payment/fail and /payment/cancel forgery must NOT cancel pending payment
        $this->get("/payment/fail?tran_id={$payment->transaction_reference}");
        $this->assertEquals('PENDING', $payment->fresh()->status);

        $this->get("/payment/cancel?tran_id={$payment->transaction_reference}");
        $this->assertEquals('PENDING', $payment->fresh()->status);

        $this->actingAs($otherCustomer)->get("/payment/cancel?tran_id={$payment->transaction_reference}");
        $this->assertEquals('PENDING', $payment->fresh()->status);

        // 6. Valid authenticated owner in sandbox mode CAN complete sandbox payment
        config(['sslcommerz.force_live_in_tests' => false]);
        $okResp = $this->actingAs($customer)
            ->post('/payment/success', [
                'tran_id' => $payment->transaction_reference,
                'mode' => 'sandbox_simulator',
                'channel' => 'BKASH',
            ]);
        $okResp->assertStatus(302);
        $this->assertEquals('PAID', $payment->fresh()->status);
        $this->assertEquals('PAID', $invoice->fresh()->status);
        Auth::logout();

        // 7. Valid HMAC sandbox_sig CAN complete sandbox IPN without session auth
        [, , , , , $hmacInvoice, $hmacPayment] = $this->createRepairOrderPaymentFixture($customer);
        $sig = hash_hmac('sha256', $hmacPayment->transaction_reference . '|ipn', (string) config('app.key'));
        $this->postJson('/payment/ipn', [
            'tran_id' => $hmacPayment->transaction_reference,
            'status' => 'VALID',
            'mode' => 'sandbox_simulator',
            'sandbox_sig' => $sig,
        ])->assertStatus(200)->assertJson(['ok' => true, 'status' => 'PAID']);
        $this->assertEquals('PAID', $hmacPayment->fresh()->status);
        $this->assertEquals('PAID', $hmacInvoice->fresh()->status);
    }

    /* ========================================================================
     * SEC-02: Stored XSS & Open Redirect Prevention in Media / Document Flows
     * ======================================================================== */

    /** @test */
    public function sec02_dangerous_uris_and_open_redirects_are_rejected_across_delivery_profile_and_spare_parts()
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('customer');
        [$vendorUser, , $shop] = $this->createVendorFixture('approved', true);

        // 1. AdminDeliveryController::store rejects data:text/html, data:image/svg+xml, javascript:
        foreach ([
            'data:text/html;base64,' . base64_encode('<script>alert(1)</script>'),
            'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>'),
            'javascript:alert(document.cookie)',
        ] as $idx => $evilUri) {
            $email = "evilrider{$idx}@gmail.com";
            $this->post('/delivery-agent/register', [
                'name' => 'Test Rider',
                'phone' => '0171234567' . $idx,
                'personal_email' => $email,
                'nid_number' => '199012345' . $idx,
                'vehicle_type' => 'motorcycle',
                'license_number' => 'DL-9988' . $idx,
                'profile_picture_url' => $evilUri,
                'nid_document_url' => $evilUri,
            ]);

            $savedAgent = DeliveryAgent::where('personal_email', $email)->first();
            if ($savedAgent) {
                $this->assertNotEquals($evilUri, $savedAgent->profile_picture_url);
                $this->assertNotEquals($evilUri, $savedAgent->nid_document_url);
            }
        }

        // 2. AdminDeliveryController::viewDocument rejects SVG/HTML payloads & open redirects, hardens safe PNG headers
        $svgAgentUser = $this->createUser('delivery_agent');
        $svgAgent = DeliveryAgent::create([
            'user_id' => $svgAgentUser->id,
            'applicant_name' => 'SVG Rider',
            'applicant_phone' => '01711002233',
            'personal_email' => 'svgrider@gmail.com',
            'nid_number' => '1990554433',
            'vehicle_type' => 'bicycle',
            'license_number' => 'DL-SVG-1',
            'nid_document_url' => 'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>'),
            'license_document_url' => 'data:text/html;base64,' . base64_encode('<script>alert(1)</script>'),
            'cv_document_url' => '//evil.com/phish.pdf',
            'profile_picture_url' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            'registration_status' => 'PENDING',
            'status' => 'OFFLINE',
            'is_active' => false,
        ]);

        $svgResp = $this->actingAs($admin)->get("/admin/delivery-agents/{$svgAgent->id}/document/nid");
        $this->assertNotEquals(200, $svgResp->status());

        $htmlResp = $this->actingAs($admin)->get("/admin/delivery-agents/{$svgAgent->id}/document/license");
        $this->assertNotEquals(200, $htmlResp->status());

        $redirResp = $this->actingAs($admin)->get("/admin/delivery-agents/{$svgAgent->id}/document/cv");
        $this->assertFalse(
            $redirResp->isRedirect() && str_contains((string) $redirResp->headers->get('Location'), 'evil.com'),
            'viewDocument must not open-redirect to //evil.com'
        );

        $pngResp = $this->actingAs($admin)->get("/admin/delivery-agents/{$svgAgent->id}/document/profile");
        $pngResp->assertStatus(200);
        $this->assertEquals('nosniff', strtolower((string) $pngResp->headers->get('X-Content-Type-Options')));
        $csp = strtolower((string) $pngResp->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString('sandbox', $csp);

        // 3. ProfileController::update rejects SVG & HTML data URIs
        $originalAvatar = $customer->avatar_url;
        foreach ([
            'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>'),
            'data:text/html;base64,' . base64_encode('<script>alert(1)</script>'),
            'javascript:alert(1)',
        ] as $badAvatar) {
            $this->actingAs($customer)->post('/profile', [
                'name' => $customer->name,
                'phone' => $customer->phone,
                'avatar_url' => $badAvatar,
            ]);
            $this->assertEquals($originalAvatar, $customer->fresh()->avatar_url);
        }

        // 4. SparePartController::store rejects javascript: / data:image/svg+xml image_url
        foreach ([
            'javascript:alert(1)',
            'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>'),
        ] as $badPartImg) {
            $this->actingAs($vendorUser)->post('/vendor/spare-parts', [
                'shop_id' => $shop->id,
                'title' => 'Test Battery ' . Str::random(5),
                'part_category' => 'Battery',
                'brand' => 'Apple',
                'base_price' => 1200,
                'stock_quantity' => 5,
                'image_url' => $badPartImg,
            ]);

            $this->assertDatabaseMissing('spare_part_listings', [
                'image_url' => $badPartImg,
            ]);
        }
    }

    /* ========================================================================
     * SEC-03: Admin Middleware Never Bypasses Unauthenticated Requests
     * ======================================================================== */

    /** @test */
    public function sec03_admin_routes_reject_guests_and_non_admin_users_in_unit_tests()
    {
        $customer = $this->createUser('customer');
        [$vendorUser] = $this->createVendorFixture('approved', true);
        [$riderUser] = $this->createDeliveryAgentFixture('APPROVED', true, true);

        $adminRoutes = [
            '/admin',
            '/admin/vendors/pending',
            '/admin/financial-overview',
            '/admin/payouts/manage',
            '/admin/audit-logs',
        ];

        // Guests must be redirected to /login (web) or 401 (JSON) — NEVER allowed in PHPUnit
        foreach ($adminRoutes as $route) {
            $webResp = $this->get($route);
            $this->assertTrue(
                $webResp->isRedirect(url('/login')) || in_array($webResp->status(), [401, 403], true),
                "Guest GET {$route} unexpectedly returned {$webResp->status()}"
            );

            $jsonResp = $this->getJson($route);
            $this->assertContains($jsonResp->status(), [401, 403], "Guest JSON GET {$route} unexpectedly returned {$jsonResp->status()}");
        }

        // Non-admin roles must always get 403
        foreach ([$customer, $vendorUser, $riderUser] as $nonAdmin) {
            foreach ($adminRoutes as $route) {
                $this->actingAs($nonAdmin)->get($route)->assertStatus(403);
                $this->actingAs($nonAdmin)->getJson($route)->assertStatus(403);
            }
        }
    }

    /* ========================================================================
     * SEC-04: Double-Settlement Idempotency (SSLCommerz & bKash)
     * ======================================================================== */

    /** @test */
    public function sec04_payment_settlement_is_idempotent_on_sslcommerz_and_bkash()
    {
        // 1. PaymentGatewayController::settleSuccessfulPayment() twice -> single ledger set
        [$customer, , , , , $invoice, $sslPayment] = $this->createRepairOrderPaymentFixture();
        $notifier = app(MultiChannelNotificationService::class);
        $gatewayController = app(PaymentGatewayController::class);

        $payload = [
            'gateway_mode' => 'sandbox_simulator',
            'channel' => 'CARD',
            'val_id' => 'VAL-IDEMP-01',
        ];

        $gatewayController->settleSuccessfulPayment($sslPayment, $payload, $notifier);
        $firstCount = FinancialLedger::where('payment_id', $sslPayment->id)->count();
        $this->assertGreaterThan(0, $firstCount);

        // Re-run with stale in-memory model instance to simulate concurrent callback
        $gatewayController->settleSuccessfulPayment($sslPayment, $payload, $notifier);
        $secondCount = FinancialLedger::where('payment_id', $sslPayment->id)->count();
        $this->assertEquals($firstCount, $secondCount, 'Re-invoking SSLCommerz settlement must not duplicate ledger rows.');

        // 2. BkashGatewayController::executePin() twice -> single ledger set
        [$bkCustomer, , , , , , $bkPayment] = $this->createRepairOrderPaymentFixture($customer);
        $bkPayment->update(['payment_method' => 'BKASH']);
        $cacheKey = 'bkash_otp:' . $bkPayment->transaction_reference;
        Cache::put($cacheKey, [
            'otp_verified' => true,
            'phone' => '01903514278',
            'masked' => '019** *** 278',
            'pin_attempts' => 0,
        ], now()->addMinutes(5));

        $this->actingAs($bkCustomer)
            ->postJson("/payment/bkash/{$bkPayment->transaction_reference}/execute", [
                'pin' => '1234',
                'demo_scenario' => 'success',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'outcome' => 'success']);

        $bkLedgerCount1 = FinancialLedger::where('payment_id', $bkPayment->id)->count();
        $this->assertGreaterThan(0, $bkLedgerCount1);

        // Simulate duplicate double-submit even if cache still existed
        Cache::put($cacheKey, [
            'otp_verified' => true,
            'phone' => '01903514278',
            'masked' => '019** *** 278',
            'pin_attempts' => 0,
        ], now()->addMinutes(5));

        $this->actingAs($bkCustomer)
            ->postJson("/payment/bkash/{$bkPayment->transaction_reference}/execute", [
                'pin' => '1234',
                'demo_scenario' => 'success',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'outcome' => 'success']);

        $bkLedgerCount2 = FinancialLedger::where('payment_id', $bkPayment->id)->count();
        $this->assertEquals($bkLedgerCount1, $bkLedgerCount2, 'Re-invoking bKash executePin must not duplicate ledger rows.');
    }

    /* ========================================================================
     * SEC-05: payViaAjax Origin/Referer Enforcement & Session SameSite Lax
     * ======================================================================== */

    /** @test */
    public function sec05_pay_via_ajax_rejects_cross_origin_requests_and_session_same_site_defaults_to_lax()
    {
        [$customer, , , , $repairRequest] = $this->createRepairOrderPaymentFixture();

        $this->actingAs($customer)
            ->withHeaders(['Origin' => 'https://attacker.evil'])
            ->postJson('/payment/pay-via-ajax', [
                'repair_request_id' => $repairRequest->id,
                'payment_method' => 'BKASH',
            ])
            ->assertStatus(403);

        $this->actingAs($customer)
            ->withHeaders(['Referer' => 'https://attacker.evil/csrf-trap'])
            ->postJson('/payment/pay-via-ajax', [
                'repair_request_id' => $repairRequest->id,
                'payment_method' => 'BKASH',
            ])
            ->assertStatus(403);

        $this->assertEquals('lax', strtolower((string) config('session.same_site')));
    }

    /* ========================================================================
     * SEC-06: Secret Hiding in Serialization & Mass-Assignment Protection
     * ======================================================================== */

    /** @test */
    public function sec06_user_and_delivery_agent_hide_secrets_and_resist_privilege_mass_assignment()
    {
        $customer = $this->createUser('customer', [
            'google_id' => 'google-secret-123',
            'email_otp_code' => '998877',
            'email_otp_expires_at' => now()->addMinutes(10),
            'phone_otp_code' => '112233',
            'phone_otp_expires_at' => now()->addMinutes(10),
        ]);

        Sanctum::actingAs($customer);
        $apiPayload = $this->getJson('/api/user')->assertStatus(200)->json();

        foreach (['email_otp_code', 'phone_otp_code', 'email_otp_expires_at', 'phone_otp_expires_at', 'google_id', 'password', 'remember_token'] as $secretKey) {
            $this->assertArrayNotHasKey($secretKey, $apiPayload, "/api/user leaked {$secretKey}");
        }

        [, $agent] = $this->createDeliveryAgentFixture('APPROVED', true, true);
        $agentArray = $agent->toArray();
        foreach (['status_otp_code', 'status_otp_expires_at', 'company_password_vault'] as $agentSecret) {
            $this->assertArrayNotHasKey($agentSecret, $agentArray, "DeliveryAgent serialization leaked {$agentSecret}");
        }

        $massAssigned = new User();
        $massAssigned->fill([
            'name' => 'Privilege Tester',
            'email' => 'priv-tester@example.org',
            'role' => 'admin',
            'is_active' => true,
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'status' => 'active',
            'pending_penalty' => 0,
        ]);

        $this->assertNotEquals('admin', $massAssigned->role, 'User::$fillable must not allow mass-assigning role=admin');
        $this->assertNull($massAssigned->getAttribute('pending_penalty'));
        $this->assertNull($massAssigned->getAttribute('is_active'));
    }

    /* ========================================================================
     * SEC-07: Vendor Onboarding Auth & Pending-Vendor Operational Lockout
     * ======================================================================== */

    /** @test */
    public function sec07_unauthenticated_api_vendor_onboarding_and_pending_vendor_operations_are_blocked()
    {
        // 1. Unauthenticated POST /api/vendors/onboarding -> 401
        $this->postJson('/api/vendors/onboarding', [
            'shop_name' => 'Rogue Shop',
            'owner_name' => 'Rogue Owner',
            'business_email' => 'rogue@example.org',
            'phone' => '01711223344',
        ])->assertStatus(401);

        // 2. Pending vendor blocked across operational controllers
        [$pendingUser, $pendingProfile, $pendingShop] = $this->createVendorFixture('pending', true);
        $package = ServicePackage::create([
            'title' => 'Pending Deal Test Package',
            'device_category' => 'Mobile Phone',
            'description' => 'Screen service package',
            'fixed_price' => 1500.00,
            'estimated_hours' => 3,
            'is_active' => true,
        ]);

        $assertBlocked = function ($resp, string $context) {
            $this->assertTrue(
                in_array($resp->status(), [403, 302], true),
                "{$context} returned unexpected status {$resp->status()}"
            );
            $this->assertNotEquals(200, $resp->status(), "{$context} must not return 200");
        };

        $assertBlocked($this->actingAs($pendingUser)->getJson('/vendor/alert-settings'), 'GET /vendor/alert-settings');
        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/alert-settings', [
            'alert_phone' => '01788887777',
        ]), 'POST /vendor/alert-settings');
        $this->assertNotEquals('01788887777', $pendingProfile->fresh()->alert_phone);

        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/alert-settings/test', []), 'POST /vendor/alert-settings/test');
        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/alert-settings/subscribe', [
            'sender_phone' => $pendingUser->phone,
            'transaction_id' => 'TRX998877',
        ]), 'POST /vendor/alert-settings/subscribe');
        $this->assertDatabaseMissing('vendor_subscription_requests', ['transaction_id' => 'TRX998877']);

        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/payouts/settings', [
            'payout_method' => 'BKASH',
            'payout_account_number' => '01712345678',
        ]), 'POST /vendor/payouts/settings');
        $this->assertNotEquals('01712345678', $pendingProfile->fresh()->payout_account_number);

        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/payouts/request', [
            'payout_method' => 'BKASH',
            'payout_account_number' => '01712345678',
        ]), 'POST /vendor/payouts/request');

        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/vouchers', [
            'code' => 'PENDINGVOUCH',
            'title' => 'Pending Voucher',
            'discount_type' => 'FIXED',
            'discount_value' => 100,
        ]), 'POST /vendor/vouchers');
        $this->assertDatabaseMissing('vouchers', ['code' => 'PENDINGVOUCH']);

        $assertBlocked($this->actingAs($pendingUser)->putJson("/vendor/service-deals/packages/{$package->id}", [
            'shop_id' => $pendingShop->id,
            'deal_enabled' => true,
            'deal_price' => 1200,
        ]), 'PUT /vendor/service-deals/packages');

        $assertBlocked($this->actingAs($pendingUser)->patchJson('/vendor/ai-suggestions/preferences', [
            'shop_id' => $pendingShop->id,
        ]), 'PATCH /vendor/ai-suggestions/preferences');
        $assertBlocked($this->actingAs($pendingUser)->postJson('/vendor/ai-suggestions/generate', [
            'shop_id' => $pendingShop->id,
        ]), 'POST /vendor/ai-suggestions/generate');
    }

    /* ========================================================================
     * SEC-08: Mismatched Test Phone Rejection & Endpoint Rate Limiting
     * ======================================================================== */

    /** @test */
    public function sec08_test_alert_phone_restriction_and_public_endpoint_throttling_work()
    {
        [$vendorUser] = $this->createVendorFixture('approved', true);

        // 1. Mismatched arbitrary test_phone must be rejected
        $mismatchResp = $this->actingAs($vendorUser)
            ->post('/vendor/alert-settings/test', [
                'test_phone' => '01799887766',
            ]);
        $this->assertContains($mismatchResp->status(), [302, 403, 422]);
        $this->assertDatabaseMissing('notification_logs', [
            'recipient' => '8801799887766',
        ]);
        $this->assertDatabaseMissing('notification_logs', [
            'recipient' => '01799887766',
        ]);

        // 2. Throttle on POST /vendor/alert-settings/test (5/min)
        $hit429 = false;
        for ($i = 0; $i < 10; $i++) {
            $r = $this->actingAs($vendorUser)
                ->withServerVariables(['REMOTE_ADDR' => '10.10.10.1'])
                ->post('/vendor/alert-settings/test', []);
            if ($r->status() === 429) {
                $hit429 = true;
                break;
            }
        }
        $this->assertTrue($hit429, 'POST /vendor/alert-settings/test must enforce rate limiting (429)');
        Auth::logout();

        // 3. Throttle on GET /api/vendors/check-email
        $checkEmail429 = false;
        for ($i = 0; $i < 30; $i++) {
            $r = $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.2'])
                ->getJson('/api/vendors/check-email?email=nobody@example.org');
            if ($r->status() === 429) {
                $checkEmail429 = true;
                break;
            }
        }
        $this->assertTrue($checkEmail429, 'GET /api/vendors/check-email must enforce rate limiting (429)');

        // 4. Throttle on POST /delivery-agent/status/resend-credentials
        $resend429 = false;
        for ($i = 0; $i < 12; $i++) {
            $r = $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.3'])
                ->postJson('/delivery-agent/status/resend-credentials', [
                    'personal_email' => 'missing@gmail.com',
                ]);
            if ($r->status() === 429) {
                $resend429 = true;
                break;
            }
        }
        $this->assertTrue($resend429, 'POST /delivery-agent/status/resend-credentials must enforce rate limiting (429)');

        // 5. Throttle on POST /reviews and POST /disputes
        $customer = $this->createUser('customer');
        [, , $shop] = $this->createVendorFixture('approved', true);

        $reviews429 = false;
        for ($i = 0; $i < 25; $i++) {
            $r = $this->actingAs($customer)
                ->withServerVariables(['REMOTE_ADDR' => '10.10.10.4'])
                ->postJson('/reviews', [
                    'shop_id' => $shop->id,
                    'rating' => 5,
                    'comment' => 'Great service ' . $i,
                ]);
            if ($r->status() === 429) {
                $reviews429 = true;
                break;
            }
        }
        $this->assertTrue($reviews429, 'POST /reviews must enforce rate limiting (429)');

        $disputes429 = false;
        for ($i = 0; $i < 20; $i++) {
            $r = $this->actingAs($customer)
                ->withServerVariables(['REMOTE_ADDR' => '10.10.10.5'])
                ->postJson('/disputes', [
                    'reason' => 'Test dispute ' . $i,
                ]);
            if ($r->status() === 429) {
                $disputes429 = true;
                break;
            }
        }
        $this->assertTrue($disputes429, 'POST /disputes must enforce rate limiting (429)');
    }

    /* ========================================================================
     * SEC-09: DEMO_LOGIN_ENABLED Flag & Fail-Closed SparePart Vendor Resolver
     * ======================================================================== */

    /** @test */
    public function sec09_demo_login_disabled_blocks_auth_demo_and_spare_part_resolver_fails_closed()
    {
        $this->createUser('admin', ['email' => 'admin@meramot.demo']);

        config(['app.demo_login_enabled' => false]);
        $resp = $this->get('/auth/demo?role=admin');
        $this->assertContains($resp->status(), [403, 404]);
        $this->assertFalse(Auth::check());

        // SparePartController::resolveAuthorizedVendorProfile() must fail closed (401) for unauthenticated request
        $controller = app(SparePartController::class);
        $method = new \ReflectionMethod($controller, 'resolveAuthorizedVendorProfile');
        $method->setAccessible(true);

        $guestRequest = Request::create('/vendor/spare-parts', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $guestRequest->setUserResolver(fn () => null);

        try {
            $result = $method->invoke($controller, $guestRequest);
            $this->assertFalse(
                $result instanceof VendorProfile,
                'resolveAuthorizedVendorProfile must never return a VendorProfile for unauthenticated requests'
            );
            $this->assertTrue(
                method_exists($result, 'getStatusCode') && $result->getStatusCode() === 401,
                'resolveAuthorizedVendorProfile must abort/return 401 when unauthenticated'
            );
        } catch (HttpException $e) {
            $this->assertEquals(401, $e->getStatusCode());
        }
    }

    /* ========================================================================
     * SEC-10: Security Headers (Permissions-Policy, no-store) & AI Chat Throttle
     * ======================================================================== */

    /** @test */
    public function sec10_security_headers_and_ai_chat_throttling_are_enforced()
    {
        $admin = $this->createUser('admin');
        [$customer, , , , $repairRequest] = $this->createRepairOrderPaymentFixture();

        // 1. Permissions-Policy present on responses
        $homeResp = $this->get('/about')->assertStatus(200);
        $this->assertNotEmpty($homeResp->headers->get('Permissions-Policy'), 'Permissions-Policy header must be set');
        $this->assertEquals('nosniff', strtolower((string) $homeResp->headers->get('X-Content-Type-Options')));

        // 2. Cache-Control: no-store on authenticated /admin/* and /checkout/*
        $adminResp = $this->actingAs($admin)->get('/admin')->assertStatus(200);
        $this->assertStringContainsString('no-store', strtolower((string) $adminResp->headers->get('Cache-Control')));

        $checkoutResp = $this->actingAs($customer)->get("/checkout/payment/{$repairRequest->id}")->assertStatus(200);
        $this->assertStringContainsString('no-store', strtolower((string) $checkoutResp->headers->get('Cache-Control')));

        // 3. AI chat route throttled
        $ai429 = false;
        for ($i = 0; $i < 30; $i++) {
            $r = $this->actingAs($customer)
                ->withServerVariables(['REMOTE_ADDR' => '10.10.10.9'])
                ->postJson('/ai-consultant/message', [
                    'device_category' => 'Mobile Phone',
                    'message' => 'Screen flickering ' . $i,
                ]);
            if ($r->status() === 429) {
                $ai429 = true;
                break;
            }
        }
        $this->assertTrue($ai429, 'POST /ai-consultant/message must enforce rate limiting (429)');
    }

    /* ========================================================================
     * SEC-11: Pending / Rejected / Inactive Delivery Agent Portal & Earnings Lockout
     * ======================================================================== */

    /** @test */
    public function sec11_pending_rejected_and_inactive_delivery_agents_are_blocked_from_portal_and_earnings()
    {
        $scenarios = [
            'pending' => $this->createDeliveryAgentFixture('PENDING', false, true),
            'rejected' => $this->createDeliveryAgentFixture('REJECTED', false, true),
            'inactive_agent' => $this->createDeliveryAgentFixture('APPROVED', false, true),
            'inactive_user' => $this->createDeliveryAgentFixture('APPROVED', true, false),
        ];

        foreach ($scenarios as $label => [$riderUser, $agent]) {
            $dashResp = $this->actingAs($riderUser)->get('/delivery');
            $this->assertNotEquals(200, $dashResp->status(), "{$label} must not access GET /delivery");
            Auth::logout();

            $earnResp = $this->actingAs($riderUser)->get('/delivery/earnings');
            $this->assertNotEquals(200, $earnResp->status(), "{$label} must not access GET /delivery/earnings");
            Auth::logout();

            $this->actingAs($riderUser)->post('/delivery/payout/settings', [
                'payout_method' => 'BKASH',
                'payout_account_number' => '01799998888',
            ]);
            $this->assertNotEquals('01799998888', $agent->fresh()->payout_account_number, "{$label} must not mutate payout settings");
            Auth::logout();

            $this->actingAs($riderUser)->post('/delivery/payout/request', [
                'payout_method' => 'BKASH',
                'payout_account_number' => '01799998888',
            ]);
            $this->assertEquals(0, VendorPayout::where('delivery_agent_id', $agent->id)->count(), "{$label} must not create payout request");
            Auth::logout();
        }
    }

    /* ========================================================================
     * Gate 2 Regression Tests: bKash State, Cross-Mode HMAC, Payout Race,
     * DeliveryJob OTP/PII Redaction, AI Summary Ownership & Moderation Redirect
     * ======================================================================== */

    /** @test */
    public function gate2_bkash_endpoints_reject_failed_or_locked_payments_with_422()
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderPaymentFixture();
        $payment->update([
            'payment_method' => 'BKASH',
            'status' => 'FAILED',
            'gateway_response' => json_encode([
                'purpose' => 'repair_order',
                'invalid_page_access' => true,
            ]),
        ]);

        Cache::put('bkash_otp:' . $payment->transaction_reference, [
            'otp_hash' => Hash::make('123456'),
            'phone' => '01903514278',
            'masked' => '019** *** 278',
            'attempts' => 0,
            'otp_verified' => true,
            'sent_at' => now()->subMinute()->timestamp,
            'expires_at' => now()->addMinutes(2)->timestamp,
        ], now()->addMinutes(3));

        $this->actingAs($customer)
            ->postJson("/payment/bkash/{$payment->transaction_reference}/send-otp", [
                'phone' => '01903514278',
            ])
            ->assertStatus(422);

        $this->actingAs($customer)
            ->postJson("/payment/bkash/{$payment->transaction_reference}/verify-otp", [
                'otp' => '123456',
            ])
            ->assertStatus(422);

        $this->actingAs($customer)
            ->postJson("/payment/bkash/{$payment->transaction_reference}/execute", [
                'pin' => '1234',
                'demo_scenario' => 'success',
            ])
            ->assertStatus(422);
    }

    /** @test */
    public function gate2_payment_gateway_rejects_cross_mode_sandbox_hmac_signatures()
    {
        [$customer, , , , , $invoice, $payment] = $this->createRepairOrderPaymentFixture();
        config(['sslcommerz.force_live_in_tests' => false]);

        $cancelSig = hash_hmac('sha256', $payment->transaction_reference . '|cancel', (string) config('app.key'));
        $failSig = hash_hmac('sha256', $payment->transaction_reference . '|fail', (string) config('app.key'));

        // A cancel/fail signature must NEVER authorize /payment/success
        $this->get("/payment/success?tran_id={$payment->transaction_reference}&mode=cancel&sandbox_sig={$cancelSig}");
        $this->assertEquals('PENDING', $payment->fresh()->status);
        $this->assertEquals('ISSUED', $invoice->fresh()->status);

        $this->get("/payment/success?tran_id={$payment->transaction_reference}&mode=fail&sandbox_sig={$failSig}");
        $this->assertEquals('PENDING', $payment->fresh()->status);

        // And a cancel signature must NEVER authorize /payment/ipn
        $ipnResp = $this->postJson('/payment/ipn', [
            'tran_id' => $payment->transaction_reference,
            'status' => 'VALID',
            'mode' => 'cancel',
            'sandbox_sig' => $cancelSig,
        ]);
        $this->assertContains($ipnResp->status(), [401, 403, 422]);
        $this->assertEquals('PENDING', $payment->fresh()->status);
    }

    /** @test */
    public function gate2_vendor_payout_request_prevents_double_withdrawal_exceeding_available_to_request()
    {
        $customer = $this->createUser('customer');
        [$vendorUser, , $shop] = $this->createVendorFixture('approved', true);

        $req = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'Payout Lock Test Repair',
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 13',
            'issue_description' => 'Screen fix',
            'mode' => 'DIRECT_REPAIR',
            'status' => 'COMPLETED',
            'pickup_address' => 'Banani, Dhaka',
            'contact_phone' => $customer->phone,
            'quoted_final_amount' => 1000.00,
        ]);

        $invoice = Invoice::create([
            'repair_request_id' => $req->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-PYT-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 1000.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 80.00,
            'total_amount' => 1080.00,
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);

        $payment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req->id,
            'invoice_id' => $invoice->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'transaction_reference' => 'MRM-PYT-' . strtoupper(Str::random(6)),
            'paid_at' => now(),
        ]);

        AdminLedgerController::settleOrderWithCommission(
            1000.00,
            $shop->id,
            $payment->id,
            $invoice->id,
            0.08,
            'Payout concurrency test settlement'
        );

        // First withdrawal of full 1000 BDT succeeds (leaving 0 BDT available)
        $this->actingAs($vendorUser)->post('/vendor/payouts/request', [
            'shop_id' => $shop->id,
            'amount' => 1000.00,
            'payout_method' => 'BKASH',
            'payout_account_number' => '01712345678',
        ])->assertStatus(302);

        $this->assertEquals(1, VendorPayout::where('shop_id', $shop->id)->where('status', 'PENDING')->count());

        // Second withdrawal requesting 500 BDT (> 0 remaining) must NOT create a double-withdrawal payout
        $this->actingAs($vendorUser)->post('/vendor/payouts/request', [
            'shop_id' => $shop->id,
            'amount' => 500.00,
            'payout_method' => 'BKASH',
            'payout_account_number' => '01712345678',
        ]);

        $this->assertEquals(1, VendorPayout::where('shop_id', $shop->id)->where('status', 'PENDING')->count());
        $pendingSum = (float) VendorPayout::where('shop_id', $shop->id)->where('status', 'PENDING')->sum('amount');
        $this->assertLessThanOrEqual(1000.00, $pendingSum, 'Total pending payouts must never exceed net settled earnings');
    }

    /** @test */
    public function gate2_delivery_job_hides_otps_and_jobs_queue_enforces_role_auth_and_pii_redaction()
    {
        $customer = $this->createUser('customer', [
            'email' => 'secret-customer-pii@example.org',
            'phone' => '01911223344',
        ]);
        [, , $shop] = $this->createVendorFixture('approved', true);
        [$riderUser, $agent] = $this->createDeliveryAgentFixture('APPROVED', true, true);

        $req = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'Courier PII Redaction Job',
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 13',
            'issue_description' => 'Charging port repair',
            'mode' => 'DIRECT_REPAIR',
            'status' => 'IN_TRANSIT',
            'pickup_address' => 'Banani, Dhaka',
            'contact_phone' => '01755000111',
        ]);

        $job = DeliveryJob::create([
            'repair_request_id' => $req->id,
            'delivery_agent_id' => $agent->id,
            'direction' => 'TO_SHOP',
            'type' => 'REGULAR',
            'status' => 'IN_TRANSIT',
            'pickup_address' => 'Banani, Dhaka',
            'dropoff_address' => $shop->address,
            'pickup_otp' => '445566',
            'dropoff_otp' => '778899',
        ]);

        // 1. Model serialization hides pickup_otp and dropoff_otp
        $jobArr = $job->toArray();
        $this->assertArrayNotHasKey('pickup_otp', $jobArr);
        $this->assertArrayNotHasKey('dropoff_otp', $jobArr);

        // 2. GET /delivery/jobs-queue (JSON) -> 401 guest, 403 customer
        $this->getJson('/delivery/jobs-queue')->assertStatus(401);
        $this->actingAs($customer)->getJson('/delivery/jobs-queue')->assertStatus(403);
        Auth::logout();

        // 3. GET /api/delivery/jobs -> 403 non-courier
        Sanctum::actingAs($customer);
        $this->getJson('/api/delivery/jobs')->assertStatus(403);

        // 4. Approved courier GET /api/delivery/jobs omits OTPs and customer email/phone PII
        Sanctum::actingAs($riderUser);
        $courierResp = $this->getJson('/api/delivery/jobs')->assertStatus(200);
        $rawBody = (string) $courierResp->getContent();
        $this->assertStringNotContainsString('445566', $rawBody, 'Courier jobs JSON must omit pickup_otp');
        $this->assertStringNotContainsString('778899', $rawBody, 'Courier jobs JSON must omit dropoff_otp');
        $this->assertStringNotContainsString('secret-customer-pii@example.org', $rawBody, 'Courier jobs JSON must omit customer email PII');
        $this->assertStringNotContainsString('01911223344', $rawBody, 'Courier jobs JSON must omit customer phone PII');
        $serializedCustomer = $courierResp->json('active_jobs.0.repair_request.customer');
        $this->assertIsArray($serializedCustomer);
        $this->assertArrayNotHasKey('email', $serializedCustomer);
        $this->assertArrayNotHasKey('phone', $serializedCustomer);
    }

    /** @test */
    public function gate2_ai_summary_endpoints_enforce_ownership_and_approved_vendor_status()
    {
        $owner = $this->createUser('customer');
        $otherCustomer = $this->createUser('customer');
        [$pendingVendorUser] = $this->createVendorFixture('pending', true);
        [, , $shop] = $this->createVendorFixture('approved', true);

        $req = RepairRequest::create([
            'customer_id' => $owner->id,
            'requested_shop_id' => $shop->id,
            'title' => 'AI Summary Auth Guard Test',
            'device_type' => 'Mobile Phone',
            'brand' => 'Samsung',
            'model_name' => 'Galaxy S23',
            'issue_description' => 'Display lines',
            'mode' => 'CHECKUP_ONLY',
            'status' => 'PENDING',
            'pickup_address' => 'Banani, Dhaka',
            'contact_phone' => $owner->phone,
        ]);

        // Non-owner customer must receive 403 on POST /api/requests/{id}/ai-summary
        Sanctum::actingAs($otherCustomer);
        $this->postJson("/api/requests/{$req->id}/ai-summary")->assertStatus(403);

        // Pending vendor must be blocked (403) on POST /vendor/request-details/{id}/regenerate
        $this->actingAs($pendingVendorUser)
            ->postJson("/vendor/request-details/{$req->id}/regenerate")
            ->assertStatus(403);
    }

    /** @test */
    public function gate2_admin_moderation_moderate_review_rejects_open_redirect()
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('customer');
        [, , $shop] = $this->createVendorFixture('approved', true);

        $review = ShopReview::create([
            'repair_shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'rating' => 2,
            'review_comment' => 'Inappropriate test review comment for moderation.',
            'is_verified_purchase' => false,
        ]);

        $resp = $this->actingAs($admin)->post("/admin/reviews/{$review->id}/moderate", [
            'action_type' => 'delete_only',
            'reason' => 'Moderation audit test',
            'redirect_to' => '//evil.com/phish',
        ]);

        $location = (string) $resp->headers->get('Location');
        $this->assertFalse(
            str_contains(strtolower($location), 'evil.com'),
            "moderateReview must reject open redirect to //evil.com (got: {$location})"
        );
    }
}
