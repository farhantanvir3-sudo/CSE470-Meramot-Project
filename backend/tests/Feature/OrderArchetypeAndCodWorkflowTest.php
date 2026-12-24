<?php

namespace Tests\Feature;

use App\Http\Controllers\VendorBranchController;
use App\Http\Controllers\VendorPayoutController;
use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\IssuedWarranty;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\DeliveryLifecycleService;
use App\Services\OrderPricingEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrderArchetypeAndCodWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function createAdminUser(): User
    {
        return User::create([
            'name' => 'Platform Admin',
            'email' => 'admin-' . uniqid() . '@meramot.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
            'phone' => '01710000001',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
    }

    private function createCustomerUser(string $name = 'Customer One', string $phone = '01711000111'): User
    {
        return User::create([
            'name' => $name,
            'email' => 'customer-' . uniqid() . '@meramot.test',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'phone' => $phone,
            'address' => 'House 12, Road 11, Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
    }

    private function createVendorWithShop(string $shopName = 'Dhaka Parts Hub', float $commissionRate = 8.0): array
    {
        $vendorUser = User::create([
            'name' => $shopName . ' Owner',
            'email' => 'vendor-' . uniqid() . '@meramot.test',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'phone' => '017' . random_int(10000000, 99999999),
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);

        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'alert_phone' => $vendorUser->phone,
            'shop_name' => $shopName,
            'brand_name' => $shopName,
            'business_license_no' => 'TRAD-' . strtoupper(Str::random(6)),
            'nid_number' => (string) random_int(1000000000, 9999999999),
            'verification_status' => 'approved',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_address' => 'Road 11, Banani, Dhaka',
            'categories' => ['SPARE_PARTS', 'IN_SHOP_REPAIR', 'COURIER_PICKUP'],
            'specialties' => ['Mobile Repair', 'Soldering Tools'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'spare_parts' => true,
            'commission_rate' => $commissionRate,
            'rating' => 4.8,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => $shopName,
            'slug' => Str::slug($shopName) . '-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'phone' => $vendorUser->phone,
            'email' => $vendorUser->email,
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'categories' => ['SPARE_PARTS', 'IN_SHOP_REPAIR', 'COURIER_PICKUP'],
            'specialties' => ['Mobile Repair', 'Soldering Tools'],
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'accepts_direct_orders' => true,
            'inspection_fee' => 200,
            'rating' => 4.8,
            'review_count' => 12,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ]);

        return [$vendorUser, $profile, $shop];
    }

    private function createApprovedRider(): array
    {
        $riderUser = User::create([
            'name' => 'Courier Rider',
            'email' => 'rider-' . uniqid() . '@meramot.test',
            'password' => Hash::make('Password123!'),
            'role' => 'delivery_agent',
            'phone' => '01812000222',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);

        $agent = DeliveryAgent::create([
            'user_id' => $riderUser->id,
            'applicant_name' => $riderUser->name,
            'applicant_phone' => $riderUser->phone,
            'personal_email' => $riderUser->email,
            'company_email' => 'courier-' . uniqid() . '@meramot.demo',
            'nid_number' => (string) random_int(1000000000, 9999999999),
            'vehicle_type' => 'Motorcycle',
            'license_number' => 'DH-' . random_int(100000, 999999),
            'registration_status' => 'APPROVED',
            'status' => 'AVAILABLE',
            'is_active' => true,
            'approved_at' => now(),
            'current_latitude' => 23.7900,
            'current_longitude' => 90.4050,
            'total_earnings' => 0.00,
        ]);

        return [$riderUser, $agent];
    }

    private function createSparePart(RepairShop $shop, VendorProfile $profile, array $overrides = []): SparePartListing
    {
        return SparePartListing::create(array_merge([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => 'solder-wire-' . uniqid(),
            'product_group_key' => 'mechanic-solder-wire',
            'sku' => 'SKU-' . strtoupper(Str::random(6)),
            'title' => 'Mechanic 0.8mm Rosin Core Solder Wire',
            'part_category' => 'Tools, Consumables & Soldering',
            'brand' => 'Mechanic',
            'compatible_model' => 'Universal',
            'condition_label' => 'Brand New',
            'base_price' => 450.00,
            'assembly_fee' => 0.00,
            'warranty_days' => 0,
            'stock_quantity' => 20,
            'sold_count' => 1,
            'returned_count' => 0,
            'handling_hours' => 2,
            'is_active' => true,
        ], $overrides));
    }

    /** @test */
    public function pure_spare_parts_order_renders_ecommerce_tracker_copy_without_repair_labels(): void
    {
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('ElectroParts Store');
        $part = $this->createSparePart($shop, $profile);

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => 'Spare parts retail checkout.',
            'problem' => 'Spare parts retail checkout.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => '0.8mm 50g',
            'mode' => 'CHECKUP_AND_REPAIR',
            'status' => RepairRequest::STATUS_PENDING,
            'preferred_pickup' => false,
            'preferred_service_type' => 'pickup_dropoff',
            'pickup_method' => 'NONE',
            'return_method' => 'COURIER',
            'pickup_fee' => 0.00,
            'return_fee' => 80.00,
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'quoted_final_amount' => 566.00,
            'pickup_address' => 'House 12, Road 11, Banani, Dhaka',
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
            'contact_phone' => $customer->phone,
        ]);

        RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'CREATED',
            'parts_cost' => 450.00,
            'labor_cost' => 0.00,
            'final_quoted_amount' => 566.00,
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'name' => $part->title,
                'quantity' => 1,
                'unit_price' => 450.00,
                'price' => 450.00,
                'duration' => 2,
                'with_installation' => false,
            ]],
        ]);

        $response = $this->actingAs($customer)->get(route('requests.track', $repairRequest->id));

        $response->assertOk()
            ->assertSee('Track Your Spare Parts Order')
            ->assertSee('Ordered Spare Parts')
            ->assertSee('1 Item')
            ->assertSee('2h prep')
            ->assertSee('Courier Delivery')
            ->assertSee('Delivery Address')
            ->assertSee('Cash on Delivery')
            ->assertDontSee('Booked Service Packages')
            ->assertDontSee('Bench Diagnosing')
            ->assertDontSee('Courier Pickup & Return', false)
            ->assertDontSee('Doorstep Pickup & Delivery (Courier Delivery)', false)
            ->assertDontSee('/support/rider-chat/1', false);
    }

    /** @test */
    public function counter_cash_settlement_logs_commission_offset_without_vendor_double_payout_or_fake_escrow(): void
    {
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Banani Counter Shop', 8.0);
        $part = $this->createSparePart($shop, $profile, ['base_price' => 1000.00]);

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => 'Store pickup cash order.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'Counter SKU',
            'status' => RepairRequest::STATUS_COMPLETED,
            'preferred_pickup' => false,
            'preferred_service_type' => 'walk_in',
            'pickup_method' => 'NONE',
            'return_method' => 'IN_SHOP',
            'pickup_fee' => 0.00,
            'return_fee' => 0.00,
            'payment_method' => 'CASH',
            'quoted_final_amount' => 1080.00,
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'contact_phone' => $customer->phone,
        ]);

        $job = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'parts_cost' => 1000.00,
            'labor_cost' => 0.00,
            'final_quoted_amount' => 1080.00,
            'completed_at' => now(),
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'quantity' => 1,
                'unit_price' => 1000.00,
                'price' => 1000.00,
                'with_installation' => false,
            ]],
        ]);

        VendorBranchController::settleCompletedJobFinancials($job->fresh(['repairRequest', 'shop.vendorProfile']));

        $cashTxn = PaymentTransaction::where('repair_request_id', $repairRequest->id)
            ->where('payment_method', 'CASH')
            ->firstOrFail();
        $this->assertSame('PAID', $cashTxn->status);

        $invoice = Invoice::where('repair_request_id', $repairRequest->id)->firstOrFail();
        $this->assertSame('PAID', $invoice->status);

        $this->assertSame(
            0,
            DB::table('escrow_ledgers')->where('repair_request_id', $repairRequest->id)->count()
        );

        $this->assertSame(
            0,
            FinancialLedger::where('payment_id', $cashTxn->id)
                ->where('entry_type', 'VENDOR_EARNING')
                ->count()
        );

        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $cashTxn->id,
            'shop_id' => $shop->id,
            'entry_type' => 'PLATFORM_COMMISSION',
            'direction' => 'CREDIT',
        ]);

        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $cashTxn->id,
            'shop_id' => $shop->id,
            'entry_type' => 'ADJUSTMENT',
            'direction' => 'DEBIT',
        ]);

        $summary = VendorPayoutController::computeShopEscrowSummary([$shop->id]);
        $this->assertGreaterThan(0.0, $summary['cod_commission_owed']);
        $this->assertEquals(0.0, $summary['available_to_request']);
    }

    /** @test */
    public function rider_cod_collection_and_admin_remit_cod_settle_once_without_fake_escrow(): void
    {
        $admin = $this->createAdminUser();
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Courier COD Parts Shop', 8.0);
        [, $agent] = $this->createApprovedRider();
        $part = $this->createSparePart($shop, $profile, ['base_price' => 1000.00]);

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => 'Courier COD spare part order.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'COD-SKU',
            'status' => RepairRequest::STATUS_READY_FOR_DISPATCH,
            'preferred_pickup' => false,
            'preferred_service_type' => 'pickup_dropoff',
            'pickup_method' => 'NONE',
            'return_method' => 'COURIER',
            'pickup_fee' => 0.00,
            'return_fee' => 80.00,
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'quoted_final_amount' => 1160.00,
            'pickup_address' => 'House 12, Road 11, Banani, Dhaka',
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
            'contact_phone' => $customer->phone,
        ]);

        $job = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'READY_TO_RETURN',
            'parts_cost' => 1000.00,
            'labor_cost' => 0.00,
            'final_quoted_amount' => 1160.00,
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'quantity' => 1,
                'unit_price' => 1000.00,
                'price' => 1000.00,
                'with_installation' => false,
            ]],
        ]);

        $pricing = OrderPricingEngine::forRepairRequest($repairRequest->fresh(['repairJob', 'requestedShop.vendorProfile']));
        $expectedTotal = round((float) $pricing['total_payable'], 2);

        $lifecycle = app(DeliveryLifecycleService::class);
        $deliveryJob = $lifecycle->ensureDeliveryJob($repairRequest->fresh(), $job, 'TO_CUSTOMER');

        $this->assertTrue((bool) $deliveryJob->is_cod);
        $this->assertEqualsWithDelta($expectedTotal, (float) $deliveryJob->cod_amount, 0.01);
        $this->assertSame('PARTS_DELIVERY', $deliveryJob->shipment_purpose);
        $this->assertStringStartsWith('MRM-DLV-', (string) $deliveryJob->tracking_code);

        $lifecycle->acceptJob($deliveryJob->id, $agent);
        $lifecycle->advanceMilestone($deliveryJob->id, $agent, 'DISPATCHED');
        $lifecycle->advanceMilestone($deliveryJob->id, $agent, 'PICKED_UP', $deliveryJob->pickup_otp, true);
        $lifecycle->advanceMilestone($deliveryJob->id, $agent, 'IN_TRANSIT');

        $codBlocked = false;
        try {
            $lifecycle->advanceMilestone(
                $deliveryJob->id,
                $agent,
                'DELIVERED',
                $deliveryJob->dropoff_otp,
                true,
                true,
                false
            );
        } catch (ValidationException $e) {
            $codBlocked = array_key_exists('cod_collected', $e->errors());
        }
        $this->assertTrue($codBlocked, 'Expected ValidationException when completing COD delivery without codCollected=true.');

        $delivered = $lifecycle->advanceMilestone(
            $deliveryJob->id,
            $agent,
            'DELIVERED',
            $deliveryJob->dropoff_otp,
            true,
            true,
            true
        );

        $this->assertNotNull($delivered->cod_collected_at);
        $this->assertNull($delivered->cod_remitted_at);

        $this->assertSame(
            0,
            DB::table('escrow_ledgers')->where('repair_request_id', $repairRequest->id)->count()
        );
        $this->assertSame(
            0,
            FinancialLedger::where('shop_id', $shop->id)->where('entry_type', 'VENDOR_EARNING')->count()
        );

        $this->actingAs($admin)
            ->post(route('admin.financial-overview.remit-cod', $deliveryJob->id))
            ->assertRedirect()
            ->assertSessionHas('success');

        $deliveryJob->refresh();
        $this->assertNotNull($deliveryJob->cod_remitted_at);

        $this->assertSame(
            1,
            FinancialLedger::where('shop_id', $shop->id)->where('entry_type', 'VENDOR_EARNING')->count()
        );
        $this->assertSame(
            1,
            FinancialLedger::where('shop_id', $shop->id)->where('entry_type', 'PLATFORM_COMMISSION')->count()
        );

        // Re-submitting remittance must not settle a second time
        $this->actingAs($admin)
            ->post(route('admin.financial-overview.remit-cod', $deliveryJob->id))
            ->assertRedirect()
            ->assertSessionHas('warning');

        $this->assertSame(
            1,
            FinancialLedger::where('shop_id', $shop->id)->where('entry_type', 'VENDOR_EARNING')->count()
        );
        $this->assertSame(
            1,
            FinancialLedger::where('shop_id', $shop->id)->where('entry_type', 'PLATFORM_COMMISSION')->count()
        );
    }

    /** @test */
    public function failed_online_payment_never_flips_to_paid_on_completion_and_unpaid_cod_refund_blocked(): void
    {
        $admin = $this->createAdminUser();
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Integrity Check Workshop', 8.0);
        $part = $this->createSparePart($shop, $profile, ['base_price' => 900.00]);

        $onlineReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => 'Failed bKash Order',
            'description' => 'Online payment failed before completion.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'BK-FAIL',
            'status' => RepairRequest::STATUS_COMPLETED,
            'pickup_method' => 'NONE',
            'return_method' => 'IN_SHOP',
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 972.00,
            'contact_phone' => $customer->phone,
        ]);

        $onlineJob = RepairJob::create([
            'repair_request_id' => $onlineReq->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'parts_cost' => 900.00,
            'labor_cost' => 0.00,
            'final_quoted_amount' => 972.00,
            'completed_at' => now(),
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'quantity' => 1,
                'unit_price' => 900.00,
                'price' => 900.00,
                'with_installation' => false,
            ]],
        ]);

        $failedBkash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $onlineReq->id,
            'amount' => 972.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'FAILED',
            'transaction_reference' => 'MRM-BK-FAIL-' . strtoupper(Str::random(6)),
        ]);

        VendorBranchController::settleCompletedJobFinancials($onlineJob->fresh(['repairRequest', 'shop.vendorProfile']));

        $failedBkash->refresh();
        $this->assertSame('FAILED', $failedBkash->status);
        $this->assertSame(
            0,
            PaymentTransaction::where('repair_request_id', $onlineReq->id)->where('status', 'PAID')->count()
        );
        $this->assertSame(
            'ISSUED',
            Invoice::where('repair_request_id', $onlineReq->id)->value('status')
        );

        // Refund attempt on an unpaid PENDING CASH transaction must be blocked
        $pendingCash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $onlineReq->id,
            'amount' => 972.00,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-COD-PEND-' . strtoupper(Str::random(6)),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.financial-overview.issue-refund'), [
                'payment_id' => $pendingCash->id,
                'refund_amount' => 500.00,
                'reason' => 'Attempting refund on unpaid COD',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(
            0,
            DB::table('refunds')->where('payment_id', $pendingCash->id)->count()
        );
    }

    /** @test */
    public function return_spare_part_order_blocked_for_installed_parts_and_refunds_pure_parts(): void
    {
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Returns Policy Shop', 8.0);
        $installPart = $this->createSparePart($shop, $profile, [
            'title' => 'iPhone 13 OLED Assembly',
            'part_category' => 'Display & Touch',
            'base_price' => 5000.00,
            'assembly_fee' => 800.00,
            'stock_quantity' => 5,
        ]);
        $retailPart = $this->createSparePart($shop, $profile, [
            'title' => 'Pure Retail Solder Wire',
            'base_price' => 600.00,
            'stock_quantity' => 10,
            'warranty_days' => 30,
        ]);

        // 1. SPARE_PART_WITH_INSTALL order cannot be returned
        $installReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_WITH_INSTALL',
            'requested_shop_id' => $shop->id,
            'title' => $installPart->title,
            'description' => 'Part with workshop installation.',
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 13',
            'status' => RepairRequest::STATUS_COMPLETED,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 5800.00,
            'contact_phone' => $customer->phone,
        ]);

        RepairJob::create([
            'repair_request_id' => $installReq->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'final_quoted_amount' => 5800.00,
            'completed_at' => now(),
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $installPart->id,
                'title' => $installPart->title,
                'quantity' => 1,
                'unit_price' => 5000.00,
                'price' => 5000.00,
                'assembly_fee' => 800.00,
                'with_installation' => true,
            ]],
        ]);

        $this->actingAs($customer)
            ->postJson(route('requests.return-parts', $installReq->id), [
                'reason' => 'Changed mind after installation',
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertSame(5, (int) $installPart->fresh()->stock_quantity);

        // 2. Pure SPARE_PART_RETAIL paid online order refunds invoice, voids warranty, and logs ledger REFUND DEBIT
        $retailReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $retailPart->title,
            'description' => 'Pure spare parts retail order.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'RT-WIRE',
            'status' => RepairRequest::STATUS_COMPLETED,
            'pickup_method' => 'NONE',
            'return_method' => 'IN_SHOP',
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 648.00,
            'contact_phone' => $customer->phone,
        ]);

        $retailJob = RepairJob::create([
            'repair_request_id' => $retailReq->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'final_quoted_amount' => 648.00,
            'completed_at' => now(),
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $retailPart->id,
                'title' => $retailPart->title,
                'quantity' => 1,
                'unit_price' => 600.00,
                'price' => 600.00,
                'with_installation' => false,
            ]],
        ]);

        $invoice = Invoice::create([
            'repair_request_id' => $retailReq->id,
            'repair_job_id' => $retailJob->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-RET-' . strtoupper(Str::random(6)),
            'subtotal_amount' => 600.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 48.00,
            'total_amount' => 648.00,
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);

        $payment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $retailReq->id,
            'invoice_id' => $invoice->id,
            'amount' => 648.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-RET-BK-' . strtoupper(Str::random(6)),
        ]);

        $warranty = IssuedWarranty::create([
            'repair_request_id' => $retailReq->id,
            'repair_job_id' => $retailJob->id,
            'customer_id' => $customer->id,
            'shop_id' => $shop->id,
            'spare_part_listing_id' => $retailPart->id,
            'line_key' => 'sp:' . $retailPart->id . ':default',
            'item_title' => $retailPart->title,
            'item_type' => 'SPARE_PART',
            'quantity' => 1,
            'unit_price' => 600.00,
            'coverage_type' => 'FULL_PROTECTION',
            'duration_days' => 30,
            'starts_at' => now(),
            'expires_at' => now()->addDays(30),
            'status' => IssuedWarranty::STATUS_ACTIVE,
        ]);

        $this->actingAs($customer)
            ->postJson(route('requests.return-parts', $retailReq->id), [
                'reason' => 'Unopened return within window',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'restored_units' => 1]);

        $this->assertSame('REFUNDED', $invoice->fresh()->status);
        $this->assertSame('VOIDED', $warranty->fresh()->status);
        $this->assertSame(11, (int) $retailPart->fresh()->stock_quantity);
        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $payment->id,
            'entry_type' => 'REFUND',
            'direction' => 'DEBIT',
            'amount' => 648.00,
        ]);
    }

    /** @test */
    public function tracking_order_route_enforces_auth_avoids_id_collision_and_hides_workshop_otp(): void
    {
        $owner = $this->createCustomerUser('Owner Customer', '01711111111');
        $stranger = $this->createCustomerUser('Other Customer', '01722222222');
        [, , $shop] = $this->createVendorWithShop('Tracking Hub');
        [, $agent] = $this->createApprovedRider();

        $repairRequest = RepairRequest::create([
            'customer_id' => $owner->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => 'Tracked Spare Part Parcel',
            'description' => 'Courier delivery order.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'TRK-01',
            'status' => RepairRequest::STATUS_OUT_FOR_DELIVERY,
            'pickup_method' => 'NONE',
            'return_method' => 'COURIER',
            'pickup_fee' => 0.00,
            'return_fee' => 80.00,
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 580.00,
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'dropoff_address' => 'Road 11, Banani, Dhaka',
            'contact_phone' => $owner->phone,
        ]);

        $job = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'OUT_FOR_DELIVERY',
            'final_quoted_amount' => 580.00,
        ]);

        // Decoy DeliveryJob created first so its ID collides with $repairRequest->id
        $decoyReq = RepairRequest::create([
            'customer_id' => $stranger->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'DIRECT_SERVICE_PACKAGE',
            'requested_shop_id' => $shop->id,
            'title' => 'Unrelated Colliding Order',
            'description' => 'Should never be loaded by /tracking/order/{id}.',
            'device_type' => 'Laptop',
            'brand' => 'Dell',
            'model_name' => 'XPS 13',
            'status' => RepairRequest::STATUS_PICKUP_SCHEDULED,
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'contact_phone' => $stranger->phone,
        ]);

        $decoyJob = RepairJob::create([
            'repair_request_id' => $decoyReq->id,
            'shop_id' => $shop->id,
            'status' => 'PICKUP_SCHEDULED',
            'final_quoted_amount' => 1500.00,
        ]);

        $decoyDelivery = DeliveryJob::create([
            'repair_request_id' => $decoyReq->id,
            'repair_job_id' => $decoyJob->id,
            'delivery_agent_id' => $agent->id,
            'direction' => 'TO_SHOP',
            'type' => 'REGULAR',
            'status' => 'IN_TRANSIT',
            'shipment_purpose' => 'DEVICE_PICKUP',
            'tracking_code' => 'MRM-PKP-DECOY-9999',
            'rider_name' => 'Other Rider',
            'rider_phone' => '01899999999',
            'pickup_address' => 'Dhanmondi, Dhaka',
            'dropoff_address' => 'Banani, Dhaka',
            'pickup_otp' => '5511',
            'dropoff_otp' => '6622',
            'fee' => 80.00,
            'is_cod' => false,
            'cod_amount' => 0.00,
        ]);

        $deliveryJob = DeliveryJob::create([
            'repair_request_id' => $repairRequest->id,
            'repair_job_id' => $job->id,
            'delivery_agent_id' => $agent->id,
            'direction' => 'TO_CUSTOMER',
            'type' => 'REGULAR',
            'status' => 'IN_TRANSIT',
            'shipment_purpose' => 'PARTS_DELIVERY',
            'tracking_code' => 'MRM-DLV-' . $repairRequest->id . '-TEST',
            'rider_name' => 'Courier Rider',
            'rider_phone' => '01812000222',
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
            'pickup_otp' => '7391',
            'dropoff_otp' => '4826',
            'fee' => 80.00,
            'is_cod' => false,
            'cod_amount' => 0.00,
        ]);

        // 1. Guest is redirected to /login
        $guestResp = $this->get(route('tracking.order', $repairRequest->id));
        $guestResp->assertRedirect(route('login'));

        // 2. Unrelated customer gets 403
        $this->actingAs($stranger)
            ->get(route('tracking.order', $repairRequest->id))
            ->assertStatus(403);

        // 3. Owning customer loads their own job (no ID collision) and sees ONLY dropoff_otp (4-digit Delivery Code)
        $ownerResp = $this->actingAs($owner)->get(route('tracking.order', $repairRequest->id));
        $ownerResp->assertOk()
            ->assertSee($deliveryJob->tracking_code)
            ->assertDontSee('MRM-PKP-DECOY-9999')
            ->assertSee('4-digit Delivery Code')
            ->assertSee('4826')
            ->assertDontSee('7391')
            ->assertDontSee('6-digit PIN');
    }

    /** @test */
    public function customer_cannot_self_complete_order_and_direct_custom_shop_is_isolated(): void
    {
        $customer = $this->createCustomerUser();
        [, , $targetShop] = $this->createVendorWithShop('Target Selected Workshop');
        [$rivalVendor, , $rivalShop] = $this->createVendorWithShop('Rival Workshop');

        $directReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_CUSTOM_SHOP',
            'order_archetype' => 'CUSTOM_REPAIR_BID',
            'requested_shop_id' => $targetShop->id,
            'title' => 'Private Direct MacBook Logic Board Repair',
            'description' => 'Sent exclusively to Target Selected Workshop.',
            'problem' => 'Sent exclusively to Target Selected Workshop.',
            'device_type' => 'Laptop',
            'brand' => 'Apple',
            'model_name' => 'MacBook Pro M2',
            'status' => RepairRequest::STATUS_BIDDING,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'contact_phone' => $customer->phone,
        ]);

        // Owning customer cannot self-complete their order
        $this->actingAs($customer)
            ->postJson("/requests/{$directReq->id}/update-status", [
                'status' => 'COMPLETED',
            ])
            ->assertStatus(403);

        // Rival vendor cannot see the DIRECT_CUSTOM_SHOP request on the Bidding Board
        $this->actingAs($rivalVendor)
            ->get(route('vendor.bidding-board'))
            ->assertOk()
            ->assertDontSee('Private Direct MacBook Logic Board Repair');

        // Rival vendor cannot submit a bid on another shop's DIRECT_CUSTOM_SHOP request
        $this->actingAs($rivalVendor)
            ->postJson(route('vendor.requests.bid', $directReq->id), [
                'shop_id' => $rivalShop->id,
                'parts_cost' => 1500,
                'labor_cost' => 800,
                'estimated_days' => 2,
            ])
            ->assertStatus(403);
    }

    /** @test */
    public function switching_to_cash_at_checkout_persists_cash_and_fails_stale_online_txn(): void
    {
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Checkout Switch Shop', 8.0);
        $part = $this->createSparePart($shop, $profile, ['base_price' => 750.00]);

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => 'Order switching from bKash to Cash.',
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'SW-CASH',
            'status' => RepairRequest::STATUS_PENDING,
            'pickup_method' => 'NONE',
            'return_method' => 'COURIER',
            'pickup_fee' => 0.00,
            'return_fee' => 80.00,
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 890.00,
            'contact_phone' => $customer->phone,
        ]);

        RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'CREATED',
            'final_quoted_amount' => 890.00,
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'quantity' => 1,
                'unit_price' => 750.00,
                'price' => 750.00,
                'with_installation' => false,
            ]],
        ]);

        $staleBkash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $repairRequest->id,
            'amount' => 890.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-STALE-BK-' . strtoupper(Str::random(6)),
            'gateway_response' => json_encode(['mode' => 'bkash_tokenized_init']),
        ]);

        $this->actingAs($customer)
            ->post(route('payment.initiate'), [
                'repair_request_id' => $repairRequest->id,
                'payment_method' => 'CASH',
            ])
            ->assertRedirect(route('requests.track', $repairRequest->id));

        $this->assertSame('CASH', $repairRequest->fresh()->payment_method);
        $this->assertSame('FAILED', $staleBkash->fresh()->status);

        $this->assertDatabaseHas('payment_transactions', [
            'repair_request_id' => $repairRequest->id,
            'payment_method' => 'CASH',
            'status' => 'PENDING',
        ]);
    }

    /** @test */
    public function on_site_home_visit_charges_zero_courier_fee(): void
    {
        $customer = $this->createCustomerUser();

        $this->actingAs($customer)
            ->post(route('requests.store'), [
                'device_type' => 'Desktop PC',
                'brand' => 'Custom',
                'model_name' => 'ATX Tower',
                'issue_title' => 'PSU replacement at home',
                'issue_description' => 'System shuts down under load, requesting on-site technician visit.',
                'on_site_visit' => 1,
                'preferred_service_type' => 'on_site',
                'pickup_method' => 'COURIER',
                'return_method' => 'COURIER',
                'contact_phone' => '01711000111',
                'pickup_address' => 'House 12, Road 11',
                'area' => 'Banani',
                'city' => 'Dhaka',
            ])
            ->assertRedirect();

        $created = RepairRequest::where('customer_id', $customer->id)
            ->where('title', 'PSU replacement at home')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('IN_SHOP', $created->pickup_method);
        $this->assertSame('IN_SHOP', $created->return_method);
        $this->assertEquals(0.0, (float) $created->pickup_fee);
        $this->assertEquals(0.0, (float) $created->return_fee);
    }
}
