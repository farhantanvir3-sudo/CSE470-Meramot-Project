<?php

namespace Tests\Feature;

use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\User;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class BkashTokenizedGatewayTest extends TestCase
{
    use RefreshDatabase;

    private function createRepairOrderFixture(float $subtotal = 1500.00, float $delivery = 120.00): array
    {
        $vendorUser = (new User())->forceFill([
            'name' => 'Vendor Owner',
            'email' => 'vendor-bkash@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'phone' => '01712000101',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $vendorUser->save();

        $vendorProfile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'alert_phone' => $vendorUser->phone,
            'shop_name' => 'Dhaka Fix Hub',
            'brand_name' => 'Dhaka Fix Hub',
            'business_license_no' => 'TRAD-BK-01',
            'nid_number' => '1990123456',
            'verification_status' => 'approved',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Mobile Phone'],
            'specialties' => ['Screen Replacement'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'commission_rate' => 8.0,
            'rating' => 4.8,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Dhaka Fix Hub',
            'slug' => 'dhaka-fix-hub-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'phone' => $vendorUser->phone,
            'email' => $vendorUser->email,
            'categories' => ['Mobile Phone'],
            'specialties' => ['Screen Replacement'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'rating' => 4.8,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ]);

        $customer = (new User())->forceFill([
            'name' => 'Customer Tester',
            'email' => 'customer-bkash@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'phone' => '01903514278',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $customer->save();

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'iPhone 13 Display Replacement',
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 13',
            'issue_description' => 'Cracked OLED panel needs replacement.',
            'status' => 'PENDING',
            'pickup_address' => 'Banani, Dhaka',
            'contact_phone' => $customer->phone,
        ]);

        $commission = round($subtotal * 0.08, 2);
        $total = round($subtotal + $commission + $delivery, 2);

        $invoice = Invoice::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'ISSUED',
            'invoice_number' => 'INV-BK-' . strtoupper(Str::random(6)),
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
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-BK-' . strtoupper(Str::random(8)),
            'gateway_response' => json_encode([
                'purpose' => 'repair_order',
                'mode' => 'bkash_tokenized_init',
            ]),
        ]);

        return [$customer, $vendorUser, $vendorProfile, $shop, $repairRequest, $invoice, $payment];
    }

    private function createVendorSmsProFixture(): array
    {
        $vendorUser = (new User())->forceFill([
            'name' => 'SMS Pro Vendor',
            'email' => 'vendor-smspro@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'phone' => '01903514278',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $vendorUser->save();

        $vendorProfile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'alert_phone' => $vendorUser->phone,
            'shop_name' => 'Gulshan Tech Lab',
            'brand_name' => 'Gulshan Tech Lab',
            'business_license_no' => 'TRAD-SMS-01',
            'nid_number' => '1991123456',
            'verification_status' => 'approved',
            'city' => 'Dhaka',
            'area' => 'Gulshan',
            'categories' => ['Laptop'],
            'specialties' => ['Motherboard Repair'],
            'notify_sms_enabled' => false,
            'sms_lead_subscription_expires_at' => null,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Gulshan Tech Lab',
            'slug' => 'gulshan-tech-lab-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Gulshan',
            'address' => 'Gulshan 2, Dhaka',
            'phone' => $vendorUser->phone,
            'email' => $vendorUser->email,
            'categories' => ['Laptop'],
            'specialties' => ['Motherboard Repair'],
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ]);

        $payment = PaymentTransaction::create([
            'user_id' => $vendorUser->id,
            'repair_request_id' => null,
            'invoice_id' => null,
            'amount' => VendorSubscriptionRequest::MONTHLY_PRICE_BDT,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-SMSPRO-' . strtoupper(Str::random(10)),
            'gateway_response' => json_encode([
                'purpose' => 'vendor_sms_pro',
                'vendor_profile_id' => $vendorProfile->id,
                'mode' => 'bkash_tokenized_init',
            ]),
        ]);

        return [$vendorUser, $vendorProfile, $shop, $payment];
    }

    private function seedVerifiedOtpState(string $transactionRef, string $localPhone = '01903514278'): void
    {
        $masked = substr($localPhone, 0, 3) . ' ** *** ' . substr($localPhone, -3);
        Cache::put("bkash_otp:{$transactionRef}", [
            'otp_hash' => Hash::make('654321'),
            'phone' => $localPhone,
            'masked' => $masked,
            'attempts' => 0,
            'otp_verified' => true,
            'sent_at' => now()->timestamp,
            'expires_at' => now()->addSeconds(120)->timestamp,
        ], now()->addMinutes(5));
    }

    /** @test */
    public function send_otp_dispatches_exact_bkash_sms_format_and_masks_phone(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();
        $expectedAmount = number_format((float) $payment->amount, 2, '.', '');

        $smsMock = Mockery::mock(SmsService::class)->makePartial();
        $smsMock->shouldReceive('sendSms')
            ->once()
            ->withArgs(function (string $to, string $msg, string $eventKey) use ($expectedAmount) {
                return $to === '01903514278'
                    && $eventKey === 'BKASH_PAYMENT_OTP'
                    && str_starts_with($msg, "Do NOT share your OTP or PIN with anyone. Your bKash OTP for PAYMENT of Tk.{$expectedAmount} to MERAMOT-BD is ")
                    && preg_match('/is (\d{6})\. Expires in 2 min\.$/', $msg) === 1;
            })
            ->andReturn(['sent' => true, 'simulated' => false, 'code' => 202]);

        $this->app->instance(SmsService::class, $smsMock);

        $resp = $this->actingAs($customer)
            ->postJson(route('payment.bkash.send-otp', $payment->transaction_reference), [
                'phone' => '01903514278',
            ]);

        $resp->assertOk()
            ->assertJson([
                'ok' => true,
                'masked_phone' => '019 ** *** 278',
                'resend_in' => 30,
                'expires_in' => 120,
                'sms_simulated' => false,
                'sms_sent' => true,
                'demo_otp' => null,
            ]);

        // Immediate resend must be throttled with HTTP 429
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.send-otp', $payment->transaction_reference), [
                'phone' => '01903514278',
            ])
            ->assertStatus(429)
            ->assertJson(['ok' => false]);
    }

    /** @test */
    public function send_otp_rejects_invalid_wallet_number(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();

        $this->actingAs($customer)
            ->postJson(route('payment.bkash.send-otp', $payment->transaction_reference), [
                'phone' => '12345',
            ])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'statusCode' => '2001',
            ]);
    }

    /** @test */
    public function verify_otp_tracks_attempts_and_fails_transaction_after_three_wrong_tries(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();

        Cache::put("bkash_otp:{$payment->transaction_reference}", [
            'otp_hash' => Hash::make('482910'),
            'phone' => '01903514278',
            'masked' => '019 ** *** 278',
            'attempts' => 0,
            'otp_verified' => false,
            'sent_at' => now()->timestamp,
            'expires_at' => now()->addSeconds(120)->timestamp,
        ], now()->addMinutes(3));

        // Attempt 1
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.verify-otp', $payment->transaction_reference), ['otp' => '111111'])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'statusCode' => '2005',
                'attempts_remaining' => 2,
                'locked' => false,
            ]);

        // Attempt 2
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.verify-otp', $payment->transaction_reference), ['otp' => '222222'])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'statusCode' => '2005',
                'attempts_remaining' => 1,
                'locked' => false,
            ]);

        // Attempt 3 locks and fails transaction
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.verify-otp', $payment->transaction_reference), ['otp' => '333333'])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'statusCode' => '2005',
                'locked' => true,
            ]);

        $payment->refresh();
        $this->assertSame('FAILED', $payment->status);
        $this->assertSame(0, FinancialLedger::count());
        $this->assertNull(Cache::get("bkash_otp:{$payment->transaction_reference}"));
    }

    /** @test */
    public function execute_pin_with_insufficient_balance_fails_without_ledger_or_escrow_rows(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();
        $this->seedVerifiedOtpState($payment->transaction_reference);

        $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'insufficient_balance',
            ])
            ->assertOk()
            ->assertJson([
                'ok' => false,
                'outcome' => 'failed',
                'statusCode' => '2023',
                'title' => 'Payment Failed',
                'message' => 'Insufficient balance',
            ]);

        $payment->refresh();
        $meta = json_decode((string) $payment->gateway_response, true);

        $this->assertSame('FAILED', $payment->status);
        $this->assertNull($payment->fresh()->payer_phone);
        $this->assertSame('2023', $meta['statusCode'] ?? null);
        $this->assertSame(0, FinancialLedger::count());
        $this->assertSame(0, DB::table('escrow_ledgers')->count());
    }

    /** @test */
    public function execute_pin_with_wrong_pin_scenario_tracks_three_attempts_then_fails_without_ledger_or_escrow_rows(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();
        $this->seedVerifiedOtpState($payment->transaction_reference);

        // Obsolete wrong_otp scenario must now be rejected by validation
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'wrong_otp',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['demo_scenario']);

        // Attempt 1 -> retry with 2 left
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'wrong_pin',
            ])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'outcome' => 'retry',
                'statusCode' => '2015',
                'attempts_remaining' => 2,
                'locked' => false,
            ]);
        $this->assertSame('PENDING', $payment->fresh()->status);

        // Attempt 2 -> retry with 1 left
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'wrong_pin',
            ])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'outcome' => 'retry',
                'statusCode' => '2015',
                'attempts_remaining' => 1,
                'locked' => false,
            ]);
        $this->assertSame('PENDING', $payment->fresh()->status);

        // Attempt 3 -> locks & fails transaction with Code 2015
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'wrong_pin',
            ])
            ->assertOk()
            ->assertJson([
                'ok' => false,
                'outcome' => 'failed',
                'locked' => true,
                'statusCode' => '2015',
                'title' => 'Payment Failed',
                'message' => 'Wrong PIN count exceeded',
            ]);

        $payment->refresh();
        $meta = json_decode((string) $payment->gateway_response, true);

        $this->assertSame('FAILED', $payment->status);
        $this->assertNull($payment->fresh()->payer_phone);
        $this->assertSame('2015', $meta['statusCode'] ?? null);
        $this->assertSame('Wrong PIN count exceeded', $meta['statusMessage'] ?? null);
        $this->assertSame(0, FinancialLedger::count());
        $this->assertSame(0, DB::table('escrow_ledgers')->count());
        $this->assertNull(Cache::get("bkash_otp:{$payment->transaction_reference}"));
    }

    /** @test */
    public function execute_pin_success_for_repair_order_settles_invoice_escrow_and_ledger(): void
    {
        [$customer, , , , , $invoice, $payment] = $this->createRepairOrderFixture(1500.00, 120.00);
        $this->seedVerifiedOtpState($payment->transaction_reference, '01712345678');

        $resp = $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'success',
            ]);

        $resp->assertOk()
            ->assertJson([
                'ok' => true,
                'outcome' => 'success',
                'statusCode' => '0000',
                'title' => 'Payment Successful',
            ]);

        $trxId = $resp->json('trx_id');
        $this->assertNotEmpty($trxId);
        $this->assertStringStartsWith('BK', $trxId);

        $payment->refresh();
        $invoice->refresh();
        $meta = json_decode((string) $payment->gateway_response, true);

        $this->assertSame('PAID', $payment->status);
        $this->assertSame('PAID', $invoice->status);
        $this->assertSame('01712345678', $payment->fresh()->payer_phone);
        $this->assertSame('01712345678', $meta['payer_phone'] ?? null);
        $this->assertSame($trxId, $meta['bkash_trx_id'] ?? null);
        $this->assertSame('0000', $meta['statusCode'] ?? null);

        $this->assertDatabaseHas('escrow_ledgers', [
            'payment_id' => $payment->id,
            'action' => 'HOLD',
        ]);

        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $payment->id,
            'entry_type' => 'CUSTOMER_PAYMENT',
            'direction' => 'CREDIT',
        ]);

        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $payment->id,
            'entry_type' => 'DELIVERY_FEE',
            'direction' => 'CREDIT',
        ]);

        $customerLedger = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'CUSTOMER_PAYMENT')
            ->firstOrFail();
        $this->assertStringContainsString('01712345678', (string) $customerLedger->description);

        $deliveryLedger = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'DELIVERY_FEE')
            ->firstOrFail();
        $this->assertStringContainsString('01712345678', (string) $deliveryLedger->description);

        $pdfResponse = $this->actingAs($customer)
            ->get(route('invoices.pdf', $invoice->id));
        $pdfResponse->assertOk();
        $pdfBody = (string) $pdfResponse->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdfBody);
        $this->assertStringContainsString('bKash: 01712345678', $pdfBody);
    }

    /** @test */
    public function execute_pin_success_for_vendor_sms_pro_activates_subscription_and_logs_commission(): void
    {
        [$vendorUser, $vendorProfile, $shop, $payment] = $this->createVendorSmsProFixture();
        $this->seedVerifiedOtpState($payment->transaction_reference);

        $resp = $this->actingAs($vendorUser)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'success',
            ]);

        $resp->assertOk()
            ->assertJson([
                'ok' => true,
                'outcome' => 'success',
                'statusCode' => '0000',
                'title' => 'Payment Successful',
            ]);

        $trxId = $resp->json('trx_id');
        $payment->refresh();
        $vendorProfile->refresh();
        $meta = json_decode((string) $payment->gateway_response, true);

        $this->assertSame('PAID', $payment->status);
        $this->assertSame('01903514278', $payment->fresh()->payer_phone);
        $this->assertSame('01903514278', $meta['payer_phone'] ?? null);
        $this->assertTrue($vendorProfile->hasActiveSmsLeadSubscription());
        $this->assertTrue((bool) $vendorProfile->notify_sms_enabled);
        $this->assertSame(
            VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY,
            $vendorProfile->sms_lead_plan_code
        );

        $this->assertDatabaseHas('vendor_subscription_requests', [
            'vendor_profile_id' => $vendorProfile->id,
            'transaction_id' => $trxId,
            'status' => VendorSubscriptionRequest::STATUS_APPROVED,
            'payment_channel' => 'BKASH_GATEWAY',
            'sender_phone' => '01903514278',
        ]);

        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $payment->id,
            'shop_id' => $shop->id,
            'entry_type' => 'PLATFORM_COMMISSION',
            'direction' => 'CREDIT',
            'amount' => VendorSubscriptionRequest::MONTHLY_PRICE_BDT,
        ]);

        $commissionLedger = FinancialLedger::where('payment_id', $payment->id)
            ->where('entry_type', 'PLATFORM_COMMISSION')
            ->firstOrFail();
        $this->assertStringContainsString('01903514278', (string) $commissionLedger->description);
    }

    /** @test */
    public function send_otp_fails_loudly_with_502_when_sms_gateway_rejects(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();

        $mockSms = Mockery::mock(SmsService::class)->makePartial();
        $mockSms->shouldReceive('sendSms')
            ->once()
            ->andReturn([
                'sent' => false,
                'simulated' => false,
                'code' => 1011,
                'reason' => 'User ID not found',
            ]);
        $this->app->instance(SmsService::class, $mockSms);

        $this->actingAs($customer)
            ->postJson(route('payment.bkash.send-otp', $payment->transaction_reference), [
                'phone' => '01903514278',
            ])
            ->assertStatus(502)
            ->assertJson([
                'ok' => false,
                'statusCode' => '1011',
            ]);

        $this->assertNull(Cache::get('bkash_otp:' . $payment->transaction_reference));
    }

    /** @test */
    public function send_otp_fails_loudly_with_502_on_1032_and_never_leaks_demo_otp(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();

        $mockSms = Mockery::mock(SmsService::class)->makePartial();
        $mockSms->shouldReceive('sendSms')
            ->once()
            ->withArgs(function (string $to, string $msg, string $eventKey, $reqId, $jobId, bool $forceSim, bool $strictLive) {
                return $eventKey === 'BKASH_PAYMENT_OTP' && $forceSim === false && $strictLive === true;
            })
            ->andReturn([
                'sent' => false,
                'simulated' => false,
                'code' => 1032,
                'reason' => 'IP Not whitelisted',
            ]);
        $this->app->instance(SmsService::class, $mockSms);

        $resp = $this->actingAs($customer)
            ->postJson(route('payment.bkash.send-otp', $payment->transaction_reference), [
                'phone' => '01751577562',
            ])
            ->assertStatus(502)
            ->assertJson([
                'ok' => false,
                'statusCode' => '1032',
            ]);

        $this->assertStringContainsString('IP Not whitelisted', (string) $resp->json('statusMessage'));
        $this->assertArrayNotHasKey('demo_otp', $resp->json());
        $this->assertNull(Cache::get('bkash_otp:' . $payment->transaction_reference));
    }

    /** @test */
    public function refreshing_gateway_after_entering_otp_shows_invalid_page_access_request_and_invalidates_session(): void
    {
        [$customer, , , , , , $payment] = $this->createRepairOrderFixture();

        // 1. First load renders normal bKash checkout without invalid access flag
        $initial = $this->actingAs($customer)
            ->get(route('payment.bkash', $payment->transaction_reference))
            ->assertOk()
            ->assertSee('Your bKash Account Number')
            ->assertSee('blockClipboardShortcuts');
        $this->assertFalse((bool) $initial->viewData('invalidPageAccess'));

        // 2. Seed OTP and submit valid OTP -> reaches PIN step
        Cache::put("bkash_otp:{$payment->transaction_reference}", [
            'otp_hash' => Hash::make('654321'),
            'phone' => '01903514278',
            'masked' => '019 ** *** 278',
            'attempts' => 0,
            'otp_verified' => false,
            'sent_at' => now()->timestamp,
            'expires_at' => now()->addSeconds(120)->timestamp,
        ], now()->addMinutes(3));

        $this->actingAs($customer)
            ->postJson(route('payment.bkash.verify-otp', $payment->transaction_reference), [
                'otp' => '654321',
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        // 3. Refreshing the gateway URL after entering OTP must invalidate session and show Invalid page access request
        $refreshed = $this->actingAs($customer)
            ->get(route('payment.bkash', $payment->transaction_reference))
            ->assertOk()
            ->assertSee('Invalid page access request')
            ->assertSee('Please try again');
        $this->assertTrue((bool) $refreshed->viewData('invalidPageAccess'));

        $this->assertSame('FAILED', $payment->fresh()->status);
        $this->assertNull(Cache::get("bkash_otp:{$payment->transaction_reference}"));

        // 4. Subsequent executePin attempt on the invalidated session must be rejected
        $this->actingAs($customer)
            ->postJson(route('payment.bkash.execute', $payment->transaction_reference), [
                'pin' => '12121',
                'demo_scenario' => 'success',
            ])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'statusCode' => '2056']);

        // 5. Explicit client-side invalidate endpoint also locks a fresh session cleanly
        $payment2 = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $payment->repair_request_id,
            'invoice_id' => $payment->invoice_id,
            'amount' => $payment->amount,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-BK-' . strtoupper(Str::random(8)),
            'gateway_response' => json_encode([
                'purpose' => 'repair_order',
                'mode' => 'bkash_tokenized_init',
            ]),
        ]);
        Cache::put("bkash_otp:{$payment2->transaction_reference}", [
            'otp_hash' => Hash::make('123456'),
            'phone' => '01903514278',
            'masked' => '019 ** *** 278',
            'attempts' => 0,
            'otp_verified' => false,
            'sent_at' => now()->timestamp,
            'expires_at' => now()->addSeconds(120)->timestamp,
        ], now()->addMinutes(3));

        $this->actingAs($customer)
            ->postJson(route('payment.bkash.invalidate', $payment2->transaction_reference))
            ->assertOk()
            ->assertJson(['ok' => true, 'invalid_page_access' => true]);

        $this->assertSame('FAILED', $payment2->fresh()->status);
        $this->assertNull(Cache::get("bkash_otp:{$payment2->transaction_reference}"));
        $reloaded2 = $this->actingAs($customer)
            ->get(route('payment.bkash', $payment2->transaction_reference))
            ->assertOk()
            ->assertSee('Invalid page access request');
        $this->assertTrue((bool) $reloaded2->viewData('invalidPageAccess'));
    }

    /** @test */
    public function other_users_cannot_access_another_customers_bkash_session(): void
    {
        [, $otherUser, , , , , $payment] = $this->createRepairOrderFixture();

        $this->actingAs($otherUser)
            ->postJson(route('payment.bkash.send-otp', $payment->transaction_reference), [
                'phone' => '01903514278',
            ])
            ->assertStatus(403);
    }
}
