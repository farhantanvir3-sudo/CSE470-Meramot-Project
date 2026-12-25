<?php

namespace Tests\Unit;

use App\Models\AuditLog;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\User;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Services\MultiChannelNotificationService;
use App\Services\PaymentSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentSettlementServiceTest extends TestCase
{
    use RefreshDatabase;

    private const ALLOWED_LEDGER_ENTRY_TYPES = [
        'CUSTOMER_PAYMENT',
        'PLATFORM_COMMISSION',
        'VENDOR_EARNING',
        'VENDOR_PAYOUT',
        'DELIVERY_FEE',
        'DELIVERY_PAYOUT',
        'REFUND',
        'ADJUSTMENT',
    ];

    private function createRepairFixture(string $requestStatus = 'WAITING_PAYMENT', float $deliveryAmount = 100.00): array
    {
        $suffix = Str::lower(Str::random(6));
        $vendorUser = tap(new User(), fn (User $u) => $u->forceFill([
            'name' => 'Vendor ' . $suffix,
            'email' => "vendor-{$suffix}@example.org",
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'phone' => '017' . random_int(10000000, 99999999),
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());

        $vendorProfile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'alert_phone' => $vendorUser->phone,
            'shop_name' => 'Unit Shop ' . $suffix,
            'brand_name' => 'Unit Shop',
            'business_license_no' => 'TRD-' . random_int(10000, 99999),
            'nid_number' => '1991' . random_int(100000, 999999),
            'verification_status' => 'approved',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Mobile Phone'],
            'specialties' => ['Screen Replacement'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'commission_rate' => 10.0,
            'rating' => 4.8,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => $vendorProfile->shop_name,
            'slug' => Str::slug($vendorProfile->shop_name) . '-' . $suffix,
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

        $customer = tap(new User(), fn (User $u) => $u->forceFill([
            'name' => 'Customer ' . $suffix,
            'email' => "customer-{$suffix}@example.org",
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'phone' => '018' . random_int(10000000, 99999999),
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());

        $req = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'Galaxy S23 Display Replacement',
            'device_type' => 'Mobile Phone',
            'brand' => 'Samsung',
            'model_name' => 'Galaxy S23',
            'issue_description' => 'OLED screen cracked.',
            'mode' => 'DIRECT_REPAIR',
            'status' => $requestStatus,
            'pickup_address' => 'Banani, Dhaka',
            'contact_phone' => $customer->phone,
            'quoted_final_amount' => 2000.00,
        ]);

        if ($requestStatus === 'COMPLETED') {
            RepairJob::create([
                'repair_request_id' => $req->id,
                'shop_id' => $shop->id,
                'status' => 'COMPLETED',
                'final_quote_amount' => 2000.00,
            ]);
        }

        $subtotal = 2000.00;
        $commission = 200.00;
        $total = $subtotal + $commission + $deliveryAmount;

        $invoice = Invoice::create([
            'repair_request_id' => $req->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'ISSUED',
            'invoice_number' => 'INV-UNIT-' . strtoupper(Str::random(6)),
            'subtotal_amount' => $subtotal,
            'delivery_amount' => $deliveryAmount,
            'discount_amount' => 0.00,
            'commission_amount' => $commission,
            'total_amount' => $total,
            'issued_at' => now(),
            'due_at' => now()->addDays(2),
        ]);

        $payment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req->id,
            'invoice_id' => $invoice->id,
            'amount' => $total,
            'currency' => 'BDT',
            'payment_method' => 'SSLCOMMERZ',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-UNIT-' . strtoupper(Str::random(8)),
            'gateway_response' => json_encode(['mode' => 'sandbox_init']),
        ]);

        $staleSibling = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req->id,
            'amount' => $total,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-STALE-' . strtoupper(Str::random(8)),
            'gateway_response' => json_encode(['mode' => 'stale']),
        ]);

        return [$customer, $vendorProfile, $shop, $req, $invoice, $payment, $staleSibling];
    }

    public function test_settle_repair_order_payment_is_atomic_idempotent_and_respects_ledger_constraints(): void
    {
        [$customer, , , $req, $invoice, $payment, $staleSibling] = $this->createRepairFixture('WAITING_PAYMENT', 120.00);
        $service = app(PaymentSettlementService::class);
        $notifier = app(MultiChannelNotificationService::class);

        $wasAlreadyPaid = true;
        $settledInvoice = $service->settleRepairOrderPayment(
            $payment,
            [
                'gateway_mode' => 'sandbox_simulator',
                'channel' => 'BKASH',
                'payer_phone' => '01903514278',
                'val_id' => 'VAL-UNIT-1',
            ],
            $notifier,
            $wasAlreadyPaid
        );

        $this->assertFalse($wasAlreadyPaid);
        $this->assertSame($invoice->id, $settledInvoice->id);
        $this->assertSame('PAID', $settledInvoice->fresh()->status);
        $this->assertSame('PAID', $payment->fresh()->status);
        $this->assertSame('BKASH', $payment->fresh()->payment_method);
        $this->assertSame('FAILED', $staleSibling->fresh()->status);
        $this->assertSame('BKASH', $req->fresh()->payment_method);

        $ledgers = FinancialLedger::where('payment_id', $payment->id)->get();
        $this->assertGreaterThanOrEqual(2, $ledgers->count()); // CUSTOMER_PAYMENT + DELIVERY_FEE
        foreach ($ledgers as $entry) {
            $this->assertContains($entry->entry_type, self::ALLOWED_LEDGER_ENTRY_TYPES);
        }
        $this->assertTrue($ledgers->contains('entry_type', 'CUSTOMER_PAYMENT'));
        $this->assertTrue($ledgers->contains('entry_type', 'DELIVERY_FEE'));

        $this->assertSame(1, DB::table('escrow_ledgers')->where('payment_id', $payment->id)->where('action', 'HOLD')->count());
        $this->assertSame(1, AuditLog::where('target_resource', "payment_transactions:{$payment->id}")->count());

        // Second invocation (simulating concurrent callback with stale in-memory PENDING model) must be idempotent
        $stalePaymentModel = new PaymentTransaction(['status' => 'PENDING']);
        $stalePaymentModel->id = $payment->id;
        $stalePaymentModel->exists = true;

        $wasAlreadyPaidSecond = false;
        $service->settleRepairOrderPayment(
            $stalePaymentModel,
            ['gateway_mode' => 'sandbox_simulator', 'channel' => 'BKASH'],
            $notifier,
            $wasAlreadyPaidSecond
        );

        $this->assertTrue($wasAlreadyPaidSecond);
        $this->assertSame($ledgers->count(), FinancialLedger::where('payment_id', $payment->id)->count());
        $this->assertSame(1, DB::table('escrow_ledgers')->where('payment_id', $payment->id)->where('action', 'HOLD')->count());
        $this->assertSame(1, AuditLog::where('target_resource', "payment_transactions:{$payment->id}")->count());
    }

    public function test_settle_completed_repair_order_records_commission_split_and_escrow_release(): void
    {
        [, , , , , $payment] = $this->createRepairFixture('COMPLETED', 0.00);
        $service = app(PaymentSettlementService::class);

        $wasAlreadyPaid = false;
        $service->settleRepairOrderPayment(
            $payment,
            ['gateway_mode' => 'sandbox_simulator', 'channel' => 'CARD'],
            app(MultiChannelNotificationService::class),
            $wasAlreadyPaid
        );

        $this->assertFalse($wasAlreadyPaid);
        $ledgers = FinancialLedger::where('payment_id', $payment->id)->get();
        foreach ($ledgers as $entry) {
            $this->assertContains($entry->entry_type, self::ALLOWED_LEDGER_ENTRY_TYPES);
        }
        $this->assertTrue($ledgers->contains('entry_type', 'CUSTOMER_PAYMENT'));
        $this->assertTrue($ledgers->contains('entry_type', 'PLATFORM_COMMISSION'));
        $this->assertTrue($ledgers->contains('entry_type', 'VENDOR_EARNING'));
        $this->assertSame(1, DB::table('escrow_ledgers')->where('payment_id', $payment->id)->where('action', 'RELEASE')->count());
    }

    public function test_settle_vendor_sms_pro_subscription_is_atomic_and_idempotent(): void
    {
        [, $vendorProfile] = $this->createRepairFixture('WAITING_PAYMENT', 0.00);

        $payment = PaymentTransaction::create([
            'user_id' => $vendorProfile->user_id,
            'amount' => 199.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-SMSPRO-' . strtoupper(Str::random(6)),
            'gateway_response' => json_encode([
                'purpose' => 'vendor_sms_pro',
                'vendor_profile_id' => $vendorProfile->id,
            ]),
        ]);

        $service = app(PaymentSettlementService::class);

        $res1 = $service->settleVendorSmsProSubscription($payment, [
            'bkash_trx_id' => 'BKUNIT1234',
            'bkash_payment_id' => 'TR0011UNIT',
            'wallet_masked' => '019** *** 278',
            'payer_phone' => '01903514278',
        ]);

        $this->assertFalse($res1['already_settled']);
        $this->assertSame('PAID', $res1['payment']->status);
        $this->assertNotNull($vendorProfile->fresh()->sms_lead_subscription_expires_at);
        $this->assertTrue((bool) $vendorProfile->fresh()->notify_sms_enabled);

        $subCount1 = VendorSubscriptionRequest::where('vendor_profile_id', $vendorProfile->id)->count();
        $ledgerCount1 = FinancialLedger::where('payment_id', $payment->id)->where('entry_type', 'PLATFORM_COMMISSION')->count();
        $this->assertSame(1, $subCount1);
        $this->assertSame(1, $ledgerCount1);

        $expiryAfterFirst = $vendorProfile->fresh()->sms_lead_subscription_expires_at->toIso8601String();

        // Re-run settlement -> must return already_settled=true without duplicating subscription or ledger
        $res2 = $service->settleVendorSmsProSubscription($payment, [
            'bkash_trx_id' => 'BKUNIT9999',
            'payer_phone' => '01903514278',
        ]);

        $this->assertTrue($res2['already_settled']);
        $this->assertSame($expiryAfterFirst, $vendorProfile->fresh()->sms_lead_subscription_expires_at->toIso8601String());
        $this->assertSame(1, VendorSubscriptionRequest::where('vendor_profile_id', $vendorProfile->id)->count());
        $this->assertSame(1, FinancialLedger::where('payment_id', $payment->id)->where('entry_type', 'PLATFORM_COMMISSION')->count());
    }
}
