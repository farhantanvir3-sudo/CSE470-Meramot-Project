<?php

namespace Tests\Feature;

use App\Http\Controllers\VendorBranchController;
use App\Http\Controllers\VendorPayoutController;
use App\Models\Bid;
use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\IssuedWarranty;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\DeliveryLifecycleService;
use App\Services\OrderPricingEngine;
use Illuminate\Database\QueryException;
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
        return tap(new User(), fn (User $u) => $u->forceFill([
            'name' => 'Platform Admin',
            'email' => 'admin-' . uniqid() . '@meramot.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
            'phone' => '01710000001',
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());
    }

    private function createCustomerUser(string $name = 'Customer One', string $phone = '01711000111'): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill([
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
        ])->save());
    }

    private function createVendorWithShop(string $shopName = 'Dhaka Parts Hub', float $commissionRate = 8.0): array
    {
        $vendorUser = (new User())->forceFill([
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
        $vendorUser->save();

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
        $riderUser = (new User())->forceFill([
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
        $riderUser->save();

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

    /** @test */
    public function all_four_order_archetypes_and_pg_check_constraints_are_enforced(): void
    {
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Archetype Matrix Shop', 8.0);
        $retailPart = $this->createSparePart($shop, $profile, [
            'title' => 'Fluke Replacement Probe Set',
            'brand' => 'Fluke',
            'base_price' => 500.00,
        ]);
        $installPart = $this->createSparePart($shop, $profile, [
            'title' => 'Dell XPS 13 Replacement Battery',
            'part_category' => 'Battery & Power',
            'brand' => 'Dell',
            'base_price' => 3000.00,
            'assembly_fee' => 600.00,
            'stock_quantity' => 8,
        ]);
        $package = ServicePackage::factory()->create([
            'title' => 'Laptop Deep Thermal Repaste',
            'fixed_price' => 1500.00,
        ]);

        // 1. SPARE_PART_RETAIL via cart checkout
        $this->actingAs($customer)->postJson('/cart/add', [
            'spare_part_id' => $retailPart->id,
            'quantity' => 1,
            'include_installation' => false,
        ])->assertOk();

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'address' => 'Road 11, Banani, Dhaka',
            'phone' => '01711000111',
        ])->assertRedirect();

        $retailReq = RepairRequest::where('customer_id', $customer->id)
            ->where('order_archetype', 'SPARE_PART_RETAIL')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('DIRECT_SERVICE', $retailReq->source);
        $this->assertSame('DIRECT_REPAIR', $retailReq->mode);
        $this->assertSame('Spare Parts Order', $retailReq->model_name);
        $this->assertSame('Spare Parts Order', $retailReq->issue_category);
        $this->assertSame('courier_delivery', $retailReq->preferred_service_type);
        $this->assertSame('Fluke', $retailReq->brand);
        $this->assertNotSame($shop->name, $retailReq->brand);
        $this->assertGreaterThan(0.0, (float) $retailReq->commission_amount);
        $this->assertStringContainsString('Spare Parts Order (Archetype Matrix Shop)', (string) $retailReq->description);
        $this->assertStringContainsString('Ordered Parts:', (string) $retailReq->description);
        $this->assertStringContainsString('Ordered Spare Parts:', (string) $retailReq->problem);
        $this->assertDatabaseHas('orders', [
            'repair_request_id' => $retailReq->id,
            'order_archetype' => 'SPARE_PART_RETAIL',
            'payment_method' => 'CASH',
        ]);

        // 2. SPARE_PART_WITH_INSTALL via cart checkout
        $this->actingAs($customer)->postJson('/cart/add', [
            'spare_part_id' => $installPart->id,
            'quantity' => 1,
            'include_installation' => true,
        ])->assertOk();

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'schedule_type' => 'NOW',
            'payment_method' => 'BKASH',
            'phone' => '01711000111',
        ])->assertRedirect();

        $installReq = RepairRequest::where('customer_id', $customer->id)
            ->where('order_archetype', 'SPARE_PART_WITH_INSTALL')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('DIRECT_SERVICE', $installReq->source);
        $this->assertContains($installReq->mode, ['DIRECT_REPAIR', 'CHECKUP_AND_REPAIR']);
        $this->assertSame('IN_SHOP', $installReq->pickup_method);
        $this->assertSame('IN_SHOP', $installReq->return_method);
        $this->assertDatabaseHas('orders', [
            'repair_request_id' => $installReq->id,
            'order_archetype' => 'SPARE_PART_WITH_INSTALL',
            'payment_method' => 'BKASH',
        ]);

        // 3. DIRECT_SERVICE_PACKAGE via cart checkout
        $this->actingAs($customer)->postJson('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
        ])->assertOk();

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'address' => 'Road 11, Banani, Dhaka',
            'phone' => '01711000111',
        ])->assertRedirect();

        $packageReq = RepairRequest::where('customer_id', $customer->id)
            ->where('order_archetype', 'DIRECT_SERVICE_PACKAGE')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('DIRECT_SERVICE', $packageReq->source);
        $this->assertSame('DIRECT_REPAIR', $packageReq->mode);
        $this->assertDatabaseHas('orders', [
            'repair_request_id' => $packageReq->id,
            'order_archetype' => 'DIRECT_SERVICE_PACKAGE',
        ]);

        // 4. CUSTOM_REPAIR_BID via RepairRequestController::store
        $this->actingAs($customer)->post(route('requests.store'), [
            'device_type' => 'Laptop',
            'brand' => 'Lenovo',
            'model_name' => 'ThinkPad T14',
            'issue_title' => 'USB-C charging IC fault',
            'issue_description' => 'Laptop does not negotiate 65W USB-C PD charging.',
            'preferred_service_type' => 'walk_in',
            'contact_phone' => '01711000111',
        ])->assertRedirect();

        $customReq = RepairRequest::where('customer_id', $customer->id)
            ->where('title', 'USB-C charging IC fault')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('CUSTOM_REPAIR_BID', $customReq->order_archetype);
        $this->assertSame('MARKETPLACE', $customReq->source);
        $this->assertDatabaseHas('orders', [
            'repair_request_id' => $customReq->id,
            'order_archetype' => 'CUSTOM_REPAIR_BID',
        ]);

        // 5. PostgreSQL CHECK constraints reject invalid enums cleanly (savepoint-isolated)
        $assertCheckRejects = function (callable $fn, string $label): void {
            $rejected = false;
            try {
                DB::transaction($fn);
            } catch (QueryException $e) {
                $rejected = true;
            }
            $this->assertTrue($rejected, "Expected PostgreSQL CHECK constraint to reject invalid {$label}.");
        };

        $assertCheckRejects(function () use ($retailReq) {
            DB::table('repair_requests')->where('id', $retailReq->id)->update(['mode' => 'INVALID_MODE']);
        }, 'repair_requests.mode');

        $assertCheckRejects(function () use ($shop) {
            DB::table('financial_ledgers')->insert([
                'shop_id' => $shop->id,
                'entry_type' => 'INVALID_ENTRY_TYPE',
                'direction' => 'CREDIT',
                'amount' => 10.00,
                'description' => 'Invalid entry type check',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 'financial_ledgers.entry_type');

        $assertCheckRejects(function () use ($customer, $retailReq) {
            DB::table('payment_transactions')->insert([
                'user_id' => $customer->id,
                'repair_request_id' => $retailReq->id,
                'amount' => 100.00,
                'currency' => 'BDT',
                'payment_method' => 'BKASH',
                'status' => 'VOID',
                'transaction_reference' => 'MRM-INVALID-STATUS-' . Str::random(6),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 'payment_transactions.status');

        $assertCheckRejects(function () use ($retailReq, $shop) {
            DB::table('invoices')->insert([
                'repair_request_id' => $retailReq->id,
                'shop_id' => $shop->id,
                'type' => 'FINAL',
                'status' => 'FAILED',
                'invoice_number' => 'INV-INVALID-' . Str::random(6),
                'subtotal_amount' => 100.00,
                'delivery_amount' => 0.00,
                'discount_amount' => 0.00,
                'commission_amount' => 0.00,
                'total_amount' => 100.00,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 'invoices.status');
    }

    /** @test */
    public function historical_remediation_migration_000043_fixes_83_84_82_69_style_records_idempotently(): void
    {
        $customer = $this->createCustomerUser();
        [, $profile, $shop] = $this->createVendorWithShop('Madhobi Radio Service', 8.0);
        $part = $this->createSparePart($shop, $profile, [
            'title' => '0.3mm Lead-Free Rosin Core Solder Wire Roll Mechanic',
            'brand' => 'Mechanic',
            'base_price' => 485.00,
        ]);

        // #83-style: SPARE_PART_RETAIL CANCELLED with NULL payment_method, stale copy, NULL commission, unpaid REFUNDED BKASH txns + ISSUED invoice
        $req83 = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => "Direct Service Booking (Madhobi Radio Service)\nSchedule: Immediate\nHandover: Courier pickup & delivery\nPayment: BKASH\nSelected Services:\n1. {$part->title} × 1 — ৳485.00",
            'problem' => "Booked Direct Services:\n1. {$part->title} × 1 — ৳485.00",
            'device_type' => 'Tools, Consumables & Soldering',
            'brand' => 'Madhobi Radio Service',
            'model_name' => 'Direct Service Booking',
            'issue_category' => 'Direct Order',
            'mode' => 'DIRECT_REPAIR',
            'status' => 'CANCELLED',
            'preferred_pickup' => true,
            'preferred_service_type' => 'pickup_dropoff',
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'pickup_fee' => 80.00,
            'return_fee' => 80.00,
            'payment_method' => null,
            'checkup_fee' => 45.93,
            'commission_amount' => null,
            'quoted_final_amount' => 610.93,
            'contact_phone' => $customer->phone,
        ]);
        RepairJob::create([
            'repair_request_id' => $req83->id,
            'shop_id' => $shop->id,
            'status' => 'CANCELLED',
            'final_quoted_amount' => 610.93,
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'quantity' => 1,
                'unit_price' => 485.00,
                'with_installation' => false,
            ]],
        ]);
        $order83 = Order::create([
            'order_number' => 'ORD-2026-830001',
            'repair_request_id' => $req83->id,
            'buyer_user_id' => $customer->id,
            'buyer_role' => 'customer',
            'seller_shop_id' => $shop->id,
            'order_archetype' => 'SPARE_PART_RETAIL',
            'payment_method' => null,
            'status' => 'CANCELLED',
            'item_summary' => $part->title,
            'total_amount' => 610.93,
        ]);
        $inv83 = Invoice::create([
            'repair_request_id' => $req83->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'ISSUED',
            'invoice_number' => 'INV-83-HIST',
            'subtotal_amount' => 485.00,
            'delivery_amount' => 80.00,
            'discount_amount' => 0.00,
            'commission_amount' => 45.93,
            'total_amount' => 610.93,
            'issued_at' => now(),
            'due_at' => now()->addDay(),
        ]);
        $pt83a = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req83->id,
            'invoice_id' => $inv83->id,
            'amount' => 610.93,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'REFUNDED',
            'paid_at' => null,
            'transaction_reference' => 'MRM-83A-' . strtoupper(Str::random(6)),
        ]);
        $pt83b = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req83->id,
            'invoice_id' => $inv83->id,
            'amount' => 610.93,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'REFUNDED',
            'paid_at' => null,
            'transaction_reference' => 'MRM-83B-' . strtoupper(Str::random(6)),
        ]);

        // #84-style: SPARE_PART_RETAIL PENDING with 4 stacked PENDING BKASH txns
        $req84 = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => "Direct Service Booking (Madhobi Radio Service)\nPayment: BKASH\nSelected Services:\n1. {$part->title}",
            'problem' => "Booked Direct Services:\n1. {$part->title}",
            'device_type' => 'Spare Part',
            'brand' => 'Madhobi Radio Service',
            'model_name' => 'Direct Service Booking',
            'issue_category' => 'Direct Order',
            'mode' => 'DIRECT_REPAIR',
            'status' => 'PENDING',
            'preferred_service_type' => 'pickup_dropoff',
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'checkup_fee' => 46.50,
            'commission_amount' => null,
            'quoted_final_amount' => 611.50,
            'contact_phone' => $customer->phone,
        ]);
        RepairJob::create([
            'repair_request_id' => $req84->id,
            'shop_id' => $shop->id,
            'status' => 'CREATED',
            'final_quoted_amount' => 611.50,
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'spare_part_id' => $part->id,
                'title' => $part->title,
                'quantity' => 1,
                'unit_price' => 485.00,
                'with_installation' => false,
            ]],
        ]);
        $stacked84 = [];
        for ($i = 0; $i < 4; $i++) {
            $stacked84[] = PaymentTransaction::create([
                'user_id' => $customer->id,
                'repair_request_id' => $req84->id,
                'amount' => 611.50,
                'currency' => 'BDT',
                'payment_method' => 'BKASH',
                'status' => 'PENDING',
                'transaction_reference' => 'MRM-84-' . $i . '-' . strtoupper(Str::random(5)),
            ]);
        }

        // #82-style: DIRECT_SERVICE_PACKAGE PENDING with PAID BKASH txn + stale "Payment: CASH" text + leftover PENDING CASH txn
        $req82 = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'DIRECT_SERVICE_PACKAGE',
            'requested_shop_id' => $shop->id,
            'title' => 'Direct Package Order',
            'description' => "Direct Service Booking (Madhobi Radio Service)\nPayment: CASH\nSelected Services:\n1. Full Laptop Servicing",
            'device_type' => 'Laptop',
            'brand' => 'Madhobi Radio Service',
            'model_name' => 'Direct Service Booking',
            'status' => 'PENDING',
            'payment_method' => 'CASH',
            'checkup_fee' => 172.90,
            'commission_amount' => null,
            'quoted_final_amount' => 2172.90,
            'contact_phone' => $customer->phone,
        ]);
        $order82 = Order::create([
            'order_number' => 'ORD-2026-820001',
            'repair_request_id' => $req82->id,
            'buyer_user_id' => $customer->id,
            'buyer_role' => 'customer',
            'seller_shop_id' => $shop->id,
            'order_archetype' => 'DIRECT_SERVICE_PACKAGE',
            'payment_method' => 'CASH',
            'status' => 'PENDING',
            'item_summary' => 'Direct Package Order',
            'total_amount' => 2172.90,
        ]);
        $pt82Cash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req82->id,
            'amount' => 2172.90,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-82-CASH-' . strtoupper(Str::random(5)),
        ]);
        $pt82Bkash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req82->id,
            'amount' => 2172.90,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-82-BKASH-' . strtoupper(Str::random(5)),
        ]);

        // #69-style: Legacy order with commission_amount = NULL despite checkup_fee > 0
        $req69 = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'DIRECT_SERVICE_PACKAGE',
            'requested_shop_id' => $shop->id,
            'title' => 'Legacy Package #69',
            'description' => 'Payment: CASH',
            'device_type' => 'Desktop',
            'brand' => 'Custom',
            'model_name' => 'Legacy',
            'status' => 'COMPLETED',
            'payment_method' => 'CASH',
            'checkup_fee' => 120.00,
            'commission_amount' => null,
            'quoted_final_amount' => 1620.00,
            'contact_phone' => $customer->phone,
        ]);

        $migration = require database_path('migrations/2026_12_25_000043_remediate_historical_orders_and_spare_part_copy.php');
        $migration->up();
        // Run a second time to verify strict idempotency
        $migration->up();

        $req83->refresh();
        $order83->refresh();
        $this->assertSame('BKASH', $req83->payment_method);
        $this->assertSame('BKASH', $order83->payment_method);
        $this->assertSame('Spare Parts Order', $req83->model_name);
        $this->assertSame('Spare Parts Order', $req83->issue_category);
        $this->assertSame('courier_delivery', $req83->preferred_service_type);
        $this->assertSame('Mechanic', $req83->brand);
        $this->assertSame('NONE', $req83->pickup_method);
        $this->assertEquals(0.0, (float) $req83->pickup_fee);
        $this->assertEquals(45.93, (float) $req83->commission_amount);
        $this->assertStringContainsString('Spare Parts Order (Madhobi Radio Service)', (string) $req83->description);
        $this->assertStringContainsString('Ordered Spare Parts:', (string) $req83->description);
        $this->assertStringContainsString('Ordered Spare Parts:', (string) $req83->problem);
        $this->assertStringNotContainsString('Direct Service Booking', (string) $req83->description);
        $this->assertStringNotContainsString('Booked Direct Services', (string) $req83->problem);
        $this->assertSame('VOID', $inv83->fresh()->status);
        $this->assertSame('FAILED', $pt83a->fresh()->status);
        $this->assertSame('FAILED', $pt83b->fresh()->status);
        $this->assertSame('Voided on order cancellation before payment', json_decode((string) $pt83a->fresh()->gateway_response, true)['void_reason'] ?? null);

        $req84->refresh();
        $this->assertEquals(46.50, (float) $req84->commission_amount);
        $this->assertSame('FAILED', $stacked84[0]->fresh()->status);
        $this->assertSame('FAILED', $stacked84[1]->fresh()->status);
        $this->assertSame('FAILED', $stacked84[2]->fresh()->status);
        $this->assertSame('PENDING', $stacked84[3]->fresh()->status);

        $req82->refresh();
        $order82->refresh();
        $this->assertSame('BKASH', $req82->payment_method);
        $this->assertSame('BKASH', $order82->payment_method);
        $this->assertEquals(172.90, (float) $req82->commission_amount);
        $this->assertStringContainsString('Payment: BKASH', (string) $req82->description);
        $this->assertStringNotContainsString('Payment: CASH', (string) $req82->description);
        $this->assertSame('FAILED', $pt82Cash->fresh()->status);
        $this->assertSame('PAID', $pt82Bkash->fresh()->status);

        $this->assertEquals(120.00, (float) $req69->fresh()->commission_amount);
    }

    /** @test */
    public function payment_gateway_supersedes_duplicate_pending_txns_and_syncs_description_on_completion(): void
    {
        $customer = $this->createCustomerUser();
        [, , $shop] = $this->createVendorWithShop('Gateway Sync Workshop', 8.0);
        $package = ServicePackage::factory()->create(['fixed_price' => 1000.00]);

        $this->actingAs($customer)->postJson('/cart/add', [
            'package_id' => $package->id,
            'shop_id' => $shop->id,
        ])->assertOk();

        $this->actingAs($customer)->post('/cart/checkout/place', [
            'shop_id' => $shop->id,
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'address' => 'Road 11, Banani, Dhaka',
            'phone' => '01711000111',
        ])->assertRedirect();

        $req = RepairRequest::where('customer_id', $customer->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString('Payment: CASH', (string) $req->description);

        $initialCashTxn = PaymentTransaction::where('repair_request_id', $req->id)
            ->where('payment_method', 'CASH')
            ->firstOrFail();

        // Attempt 1: initiate BKASH online checkout
        $this->actingAs($customer)->post(route('payment.initiate'), [
            'repair_request_id' => $req->id,
            'payment_method' => 'BKASH',
        ])->assertRedirect();

        $firstBkash = PaymentTransaction::where('repair_request_id', $req->id)
            ->where('payment_method', 'BKASH')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('PENDING', $firstBkash->status);
        $this->assertSame('FAILED', $initialCashTxn->fresh()->status);

        // Attempt 2: initiate CARD online checkout -> supersedes first BKASH PENDING
        $this->actingAs($customer)->post(route('payment.initiate'), [
            'repair_request_id' => $req->id,
            'payment_method' => 'CARD',
        ])->assertRedirect();

        $this->assertSame('FAILED', $firstBkash->fresh()->status);
        $this->assertSame('Superseded by new checkout attempt', json_decode((string) $firstBkash->fresh()->gateway_response, true)['void_reason'] ?? null);

        $cardTxn = PaymentTransaction::where('repair_request_id', $req->id)
            ->where('payment_method', 'CARD')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('PENDING', $cardTxn->status);

        // Restore a stale PENDING CASH row to verify finalizeSuccessfulPayment also supersedes it
        $staleCash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req->id,
            'amount' => $cardTxn->amount,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-STALE-CASH-' . strtoupper(Str::random(5)),
        ]);

        // Attempt 3: initiate BKASH again and complete via callback
        $this->actingAs($customer)->post(route('payment.initiate'), [
            'repair_request_id' => $req->id,
            'payment_method' => 'BKASH',
        ])->assertRedirect();

        $this->assertSame('FAILED', $cardTxn->fresh()->status);
        $this->assertSame('FAILED', $staleCash->fresh()->status);

        $finalBkash = PaymentTransaction::where('repair_request_id', $req->id)
            ->where('payment_method', 'BKASH')
            ->where('status', 'PENDING')
            ->latest('id')
            ->firstOrFail();

        // Create an extra leftover PENDING CASH row right before completion to confirm completion cleanup
        $leftoverCash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req->id,
            'amount' => $finalBkash->amount,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-LEFTOVER-CASH-' . strtoupper(Str::random(5)),
        ]);

        $this->actingAs($customer)->post(route('payment.success'), [
            'tran_id' => $finalBkash->transaction_reference,
            'mode' => 'sandbox_simulator',
            'val_id' => 'SBX-VAL-SYNC-1',
            'bank_tran_id' => 'SBX-BNK-SYNC-1',
        ])->assertRedirect();

        $req->refresh();
        $this->assertSame('BKASH', $req->payment_method);
        $this->assertStringContainsString('Payment: BKASH', (string) $req->description);
        $this->assertStringNotContainsString('Payment: CASH', (string) $req->description);
        $this->assertDatabaseHas('orders', [
            'repair_request_id' => $req->id,
            'payment_method' => 'BKASH',
        ]);
        $this->assertSame('PAID', $finalBkash->fresh()->status);
        $this->assertSame('FAILED', $leftoverCash->fresh()->status);
        $this->assertSame(
            'Superseded by completed online payment',
            json_decode((string) $leftoverCash->fresh()->gateway_response, true)['void_reason'] ?? null
        );
    }

    /** @test */
    public function mistri_agent_action_service_and_vendor_analytics_respect_hardened_contracts(): void
    {
        $customer = $this->createCustomerUser();
        [$vendorUser, $profile, $shop] = $this->createVendorWithShop('Mistri Verified Store', 8.0);
        $part = $this->createSparePart($shop, $profile, [
            'title' => 'T12 Soldering Iron Tip Kit',
            'brand' => 'Hakko',
            'base_price' => 800.00,
            'stock_quantity' => 10,
        ]);

        // 1. execCustomerPlaceSparePartOrder produces clean SPARE_PART_RETAIL metadata & copy
        $placeRes = $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_place_spare_part_order',
            'payload' => [
                'spare_part_id' => $part->id,
                'quantity' => 1,
                'include_installation' => false,
                'delivery_method' => 'COURIER',
                'delivery_type' => 'REGULAR',
                'payment_method' => 'CASH',
                'phone' => '01711000111',
                'delivery_address' => 'House 12, Road 11, Banani, Dhaka',
            ],
        ])->assertOk()->json();

        $aiRetailId = (int) ($placeRes['order_id'] ?? 0);
        $aiRetailReq = RepairRequest::findOrFail($aiRetailId);
        $this->assertSame('SPARE_PART_RETAIL', $aiRetailReq->order_archetype);
        $this->assertSame('Spare Parts Order', $aiRetailReq->issue_category);
        $this->assertSame('Spare Parts Order', $aiRetailReq->model_name);
        $this->assertSame('courier_delivery', $aiRetailReq->preferred_service_type);
        $this->assertSame('Hakko', $aiRetailReq->brand);
        $this->assertGreaterThan(0.0, (float) $aiRetailReq->commission_amount);
        $this->assertStringContainsString('Ordered Spare Parts:', (string) $aiRetailReq->problem);

        // Unpaid cancel via Mistri AI marks PENDING txn -> FAILED (never REFUNDED) and ISSUED invoice -> VOID
        $unpaidInv = Invoice::create([
            'repair_request_id' => $aiRetailReq->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'ISSUED',
            'invoice_number' => 'INV-AI-UNPAID-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 800.00,
            'delivery_amount' => 80.00,
            'discount_amount' => 0.00,
            'commission_amount' => 64.00,
            'total_amount' => 944.00,
            'issued_at' => now(),
            'due_at' => now()->addDay(),
        ]);

        $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_cancel_order',
            'payload' => [
                'repair_request_id' => $aiRetailReq->id,
                'reason' => 'Ordered wrong tip kit',
            ],
        ])->assertOk();

        $this->assertSame('CANCELLED', $aiRetailReq->fresh()->status);
        $this->assertSame('VOID', $unpaidInv->fresh()->status);
        $this->assertDatabaseHas('payment_transactions', [
            'repair_request_id' => $aiRetailReq->id,
            'status' => 'FAILED',
        ]);
        $this->assertDatabaseMissing('payment_transactions', [
            'repair_request_id' => $aiRetailReq->id,
            'status' => 'REFUNDED',
        ]);

        // 2. Paid online order cancelled via Mistri AI -> REFUNDED + REFUND ledger entry
        $paidRes = $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_place_spare_part_order',
            'payload' => [
                'spare_part_id' => $part->id,
                'quantity' => 1,
                'include_installation' => false,
                'delivery_method' => 'IN_SHOP',
                'payment_method' => 'BKASH',
                'phone' => '01711000111',
            ],
        ])->assertOk()->json();

        $paidReq = RepairRequest::findOrFail((int) $paidRes['order_id']);
        $paidInv = Invoice::create([
            'repair_request_id' => $paidReq->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-AI-PAID-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 800.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 64.00,
            'total_amount' => 864.00,
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);
        $paidTxn = PaymentTransaction::where('repair_request_id', $paidReq->id)->latest('id')->firstOrFail();
        $paidTxn->update([
            'invoice_id' => $paidInv->id,
            'status' => 'PAID',
            'paid_at' => now(),
        ]);

        $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_cancel_order',
            'payload' => [
                'repair_request_id' => $paidReq->id,
                'reason' => 'Cancel paid online order',
            ],
        ])->assertOk();

        $this->assertSame('REFUNDED', $paidTxn->fresh()->status);
        $this->assertSame('REFUNDED', $paidInv->fresh()->status);
        $this->assertDatabaseHas('financial_ledgers', [
            'payment_id' => $paidTxn->id,
            'entry_type' => 'REFUND',
            'direction' => 'DEBIT',
        ]);

        // 3. execCustomerCreateRepairRequest sets CUSTOM_REPAIR_BID and folds year/specs into description
        $createRes = $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_create_repair_request',
            'payload' => [
                'device_type' => 'Laptop',
                'brand' => 'Apple',
                'model_name' => 'MacBook Air M2',
                'year' => '2023',
                'specs' => '16GB RAM, 512GB SSD',
                'issue_title' => 'Liquid spill keyboard fault',
                'issue_description' => 'Backlight and several keys stopped responding.',
                'service_mode' => 'walk_in',
                'contact_phone' => '01711000111',
            ],
        ])->assertOk()->json();

        $customAiReq = RepairRequest::findOrFail((int) ($createRes['order_id'] ?? 0));
        $this->assertSame('CUSTOM_REPAIR_BID', $customAiReq->order_archetype);
        $this->assertStringContainsString('Release Year: 2023', (string) $customAiReq->description);
        $this->assertStringContainsString('Specifications: 16GB RAM, 512GB SSD', (string) $customAiReq->description);

        // 4. VendorAnalyticsController::getPerformanceMetrics queries Bid by shop_id and 'ACCEPTED'
        Bid::factory()->create([
            'repair_request_id' => $customAiReq->id,
            'shop_id' => $shop->id,
            'proposed_cost' => 3500.00,
            'status' => 'ACCEPTED',
        ]);
        $secondReq = RepairRequest::factory()->create(['customer_id' => $customer->id, 'status' => 'BIDDING']);
        Bid::factory()->create([
            'repair_request_id' => $secondReq->id,
            'shop_id' => $shop->id,
            'proposed_cost' => 2800.00,
            'status' => 'ACTIVE',
        ]);

        $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics")
            ->assertOk()
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'shop_name' => 'Mistri Verified Store',
                    'total_bids_submitted' => 2,
                    'accepted_jobs' => 1,
                    'bidding_win_rate_percentage' => 50,
                ],
            ]);

        // Cross-tenant analytics authorization: guest 401, customer 403, other vendor 403, admin 200
        [$otherVendorUser] = $this->createVendorWithShop('Other Analytics Shop', 8.0);
        $admin = $this->createAdminUser();
        auth()->forgetGuards();
        session()->flush();
        $this->getJson("/api/vendors/{$profile->id}/analytics")->assertStatus(401);
        $this->actingAs($customer)->getJson("/api/vendors/{$profile->id}/analytics")->assertStatus(403);
        $this->actingAs($otherVendorUser)->getJson("/api/vendors/{$profile->id}/analytics")->assertStatus(403);
        $this->actingAs($admin)
            ->getJson("/api/vendors/{$profile->id}/analytics")
            ->assertOk()
            ->assertJsonPath('data.accepted_jobs', 1);
    }

    /** @test */
    public function authorization_matrix_hardens_order_bidding_branch_and_tracking_routes_without_protech_fallback(): void
    {
        $owner = $this->createCustomerUser('Matrix Owner', '01711000888');
        $stranger = $this->createCustomerUser('Matrix Stranger', '01722000888');
        $admin = $this->createAdminUser();
        [$vendorUser, $vendorProfile, $shop] = $this->createVendorWithShop('Authorized Shop', 8.0);
        [$otherVendorUser] = $this->createVendorWithShop('Other Vendor Shop', 8.0);
        [$riderUser, $agent] = $this->createApprovedRider();
        [$otherRiderUser] = $this->createApprovedRider();

        // Seed ProTech Solutions to prove guests/customers can NEVER mutate or fall back to it
        [, $protechProfile, $protechShop] = $this->createVendorWithShop('ProTech Solutions', 10.0);

        $repairRequest = RepairRequest::create([
            'customer_id' => $owner->id,
            'source' => 'MARKETPLACE',
            'order_archetype' => 'CUSTOM_REPAIR_BID',
            'title' => 'Hardened Auth Test Laptop',
            'description' => 'No power on DC jack.',
            'device_type' => 'Laptop',
            'brand' => 'HP',
            'model_name' => 'EliteBook 840',
            'status' => RepairRequest::STATUS_BIDDING,
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'contact_phone' => $owner->phone,
        ]);

        $bid = Bid::factory()->create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'proposed_cost' => 2200.00,
            'status' => 'ACTIVE',
        ]);

        $job = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'OUT_FOR_DELIVERY',
            'final_quoted_amount' => 2200.00,
        ]);

        $deliveryJob = DeliveryJob::create([
            'repair_request_id' => $repairRequest->id,
            'repair_job_id' => $job->id,
            'delivery_agent_id' => $agent->id,
            'direction' => 'TO_CUSTOMER',
            'type' => 'REGULAR',
            'status' => 'IN_TRANSIT',
            'pickup_address' => 'Banani, Dhaka',
            'dropoff_address' => 'Dhanmondi, Dhaka',
        ]);

        $resetGuest = function (): void {
            auth()->forgetGuards();
            session()->flush();
        };

        // 1. /requests/{id}/track
        $resetGuest();
        $this->get(route('requests.track', $repairRequest->id))->assertRedirect(route('login'));
        $this->actingAs($stranger)->get(route('requests.track', $repairRequest->id))->assertStatus(403);
        $this->actingAs($owner)->get(route('requests.track', $repairRequest->id))->assertOk();
        $this->actingAs($vendorUser)->get(route('requests.track', $repairRequest->id))->assertOk();
        $this->actingAs($riderUser)->get(route('requests.track', $repairRequest->id))->assertOk();
        $this->actingAs($admin)->get(route('requests.track', $repairRequest->id))->assertOk();

        // 2. /checkout/payment/{id}
        $resetGuest();
        $this->get(route('payment.checkout', $repairRequest->id))->assertRedirect(route('login'));
        $this->actingAs($stranger)->get(route('payment.checkout', $repairRequest->id))->assertStatus(403);
        $this->actingAs($vendorUser)->get(route('payment.checkout', $repairRequest->id))->assertStatus(403);

        // 3. /requests/{id}/invoice (no Invoice row may be created by unauthorized caller!)
        $repairRequest->update(['status' => RepairRequest::STATUS_ASSIGNED, 'selected_bid_id' => $bid->id]);
        $resetGuest();
        $this->get(route('requests.invoice', $repairRequest->id))->assertRedirect(route('login'));
        $this->actingAs($stranger)->get(route('requests.invoice', $repairRequest->id))->assertStatus(403);
        $this->assertSame(0, Invoice::where('repair_request_id', $repairRequest->id)->count());
        $this->actingAs($owner)->get(route('requests.invoice', $repairRequest->id))->assertRedirect();
        $this->assertSame(1, Invoice::where('repair_request_id', $repairRequest->id)->count());

        // 4. /requests/{id}/available-transitions
        $resetGuest();
        $this->getJson("/requests/{$repairRequest->id}/available-transitions")->assertStatus(401);
        $this->actingAs($stranger)->getJson("/requests/{$repairRequest->id}/available-transitions")->assertStatus(403);
        $this->actingAs($owner)->getJson("/requests/{$repairRequest->id}/available-transitions")->assertOk();

        // 5. Bidding web & API routes + ProTech Solutions non-fallback
        $repairRequest->update(['status' => RepairRequest::STATUS_BIDDING]);
        $resetGuest();
        $this->postJson("/requests/{$repairRequest->id}/bids", [
            'parts_cost' => 1000,
            'labor_cost' => 500,
            'estimated_days' => 2,
        ])->assertStatus(401);
        $this->postJson("/api/requests/{$repairRequest->id}/bids", [
            'parts_cost' => 1000,
            'labor_cost' => 500,
            'estimated_days' => 2,
        ])->assertStatus(401);
        $this->actingAs($stranger)->postJson("/api/requests/{$repairRequest->id}/bids", [
            'vendor_profile_id' => $protechProfile->id,
            'shop_id' => $protechShop->id,
            'parts_cost' => 1000,
            'labor_cost' => 500,
            'estimated_days' => 2,
        ])->assertStatus(403);
        $this->assertSame(0, Bid::where('shop_id', $protechShop->id)->count());

        // 6. /api/tracking/ping
        $resetGuest();
        $this->postJson('/api/tracking/ping', [
            'delivery_job_id' => $deliveryJob->id,
            'latitude' => 23.8001,
            'longitude' => 90.4101,
        ])->assertStatus(401);
        $this->actingAs($stranger)->postJson('/api/tracking/ping', [
            'delivery_job_id' => $deliveryJob->id,
            'latitude' => 23.8001,
            'longitude' => 90.4101,
        ])->assertStatus(403);
        $this->actingAs($otherRiderUser)->postJson('/api/tracking/ping', [
            'delivery_job_id' => $deliveryJob->id,
            'latitude' => 23.8001,
            'longitude' => 90.4101,
        ])->assertStatus(403);
        $this->actingAs($riderUser)->postJson('/api/tracking/ping', [
            'delivery_job_id' => $deliveryJob->id,
            'latitude' => 23.8001,
            'longitude' => 90.4101,
        ])->assertOk();

        // 7. /api/bids/{id}/accept & /api/bids/{id}/withdraw
        $resetGuest();
        $this->postJson("/api/bids/{$bid->id}/accept")->assertStatus(401);
        $this->actingAs($stranger)->postJson("/api/bids/{$bid->id}/accept")->assertStatus(403);
        $resetGuest();
        $this->postJson("/api/bids/{$bid->id}/withdraw")->assertStatus(401);
        $this->actingAs($otherVendorUser)->postJson("/api/bids/{$bid->id}/withdraw")->assertStatus(403);

        // 8. /api/vendors/branches* (guests 401, customers/other vendors 403, ProTech untouched)
        $resetGuest();
        $this->postJson('/api/vendors/branches/toggle', ['vendor_profile_id' => $protechProfile->id])->assertStatus(401);
        $this->actingAs($stranger)->postJson('/api/vendors/branches/toggle', ['vendor_profile_id' => $protechProfile->id])->assertStatus(403);
        $resetGuest();
        $this->postJson('/api/vendors/branches', [
            'vendor_profile_id' => $protechProfile->id,
            'branch_name' => 'Hijack Branch',
            'latitude' => 23.79,
            'longitude' => 90.40,
            'gps_address' => 'Banani',
            'address' => 'Banani',
            'city' => 'Dhaka',
            'area' => 'Banani',
        ])->assertStatus(401);
        $this->actingAs($stranger)->postJson('/api/vendors/branches', [
            'vendor_profile_id' => $protechProfile->id,
            'branch_name' => 'Hijack Branch',
            'latitude' => 23.79,
            'longitude' => 90.40,
            'gps_address' => 'Banani',
            'address' => 'Banani',
            'city' => 'Dhaka',
            'area' => 'Banani',
        ])->assertStatus(403);
        $resetGuest();
        $this->patchJson("/api/vendors/branches/{$protechShop->id}", [
            'latitude' => 23.79,
            'longitude' => 90.40,
            'gps_address' => 'Banani',
            'same_as_gps_location' => true,
            'city' => 'Dhaka',
            'area' => 'Banani',
        ])->assertStatus(401);
        $this->actingAs($otherVendorUser)->patchJson("/api/vendors/branches/{$protechShop->id}", [
            'latitude' => 23.79,
            'longitude' => 90.40,
            'gps_address' => 'Banani',
            'same_as_gps_location' => true,
            'city' => 'Dhaka',
            'area' => 'Banani',
        ])->assertStatus(403);

        $this->assertFalse((bool) $protechProfile->fresh()->is_branched);
        $this->assertSame(1, RepairShop::where('vendor_profile_id', $protechProfile->id)->count());
    }

    /** @test */
    public function gate_two_hardening_protects_pay_via_ajax_and_hides_cancelled_pickup_and_courier_copy(): void
    {
        $owner = $this->createCustomerUser('Ajax Owner', '01711000991');
        $stranger = $this->createCustomerUser('Ajax Stranger', '01722000992');
        [, $profile, $shop] = $this->createVendorWithShop('Gate Two Shop', 8.0);
        $part = $this->createSparePart($shop, $profile, ['base_price' => 550.00]);

        // 1. Store-pickup CANCELLED SPARE_PART_RETAIL order with pickup_code & PENDING transaction
        $storePickupCancelled = RepairRequest::create([
            'customer_id' => $owner->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => "Spare Parts Order (Gate Two Shop)\nPayment: BKASH",
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'Spare Parts Order',
            'issue_category' => 'Spare Parts Order',
            'mode' => 'DIRECT_REPAIR',
            'status' => RepairRequest::STATUS_CANCELLED,
            'preferred_pickup' => false,
            'preferred_service_type' => 'store_pickup',
            'pickup_method' => 'NONE',
            'return_method' => 'IN_SHOP',
            'pickup_code' => '4921',
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 594.00,
            'contact_phone' => $owner->phone,
        ]);

        $pendingTxn = PaymentTransaction::create([
            'user_id' => $owner->id,
            'repair_request_id' => $storePickupCancelled->id,
            'amount' => 594.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-G2-PEND-' . strtoupper(Str::random(6)),
        ]);

        // Guest POST /payment/pay-via-ajax is rejected without voiding existing PENDING transactions
        auth()->forgetGuards();
        session()->flush();
        $this->post('/payment/pay-via-ajax', [
            'repair_request_id' => $storePickupCancelled->id,
            'payment_method' => 'BKASH',
        ])->assertRedirect(route('login'));

        $this->postJson('/payment/pay-via-ajax', [
            'repair_request_id' => $storePickupCancelled->id,
            'payment_method' => 'BKASH',
        ])->assertStatus(401);
        $this->assertSame('PENDING', $pendingTxn->fresh()->status);

        // Unrelated authenticated customer receives 403 without voiding existing PENDING transaction
        $this->actingAs($stranger)
            ->postJson('/payment/pay-via-ajax', [
                'repair_request_id' => $storePickupCancelled->id,
                'payment_method' => 'BKASH',
            ])
            ->assertStatus(403);
        $this->assertSame('PENDING', $pendingTxn->fresh()->status);

        // 2. CANCELLED store-pickup track view hides pickup code and counter-collection prompt
        $this->actingAs($owner)
            ->get(route('requests.track', $storePickupCancelled->id))
            ->assertOk()
            ->assertDontSee('Counter Pickup Code')
            ->assertDontSee('Collect your items in person')
            ->assertDontSee('Pickup Scheduled')
            ->assertDontSee('Out for Delivery');

        // 3. CANCELLED courier order track view hides active courier milestones and pickup copy
        $courierCancelled = RepairRequest::create([
            'customer_id' => $owner->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop->id,
            'title' => $part->title,
            'description' => "Spare Parts Order (Gate Two Shop)\nPayment: CASH",
            'device_type' => 'Spare Part',
            'brand' => 'Mechanic',
            'model_name' => 'Spare Parts Order',
            'issue_category' => 'Spare Parts Order',
            'mode' => 'DIRECT_REPAIR',
            'status' => RepairRequest::STATUS_CANCELLED,
            'preferred_pickup' => false,
            'preferred_service_type' => 'courier_delivery',
            'pickup_method' => 'NONE',
            'return_method' => 'COURIER',
            'return_fee' => 80.00,
            'payment_method' => 'CASH',
            'quoted_final_amount' => 674.00,
            'pickup_address' => 'House 12, Road 11, Banani, Dhaka',
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
            'contact_phone' => $owner->phone,
        ]);

        $courierJob = RepairJob::create([
            'repair_request_id' => $courierCancelled->id,
            'shop_id' => $shop->id,
            'status' => 'CANCELLED',
            'final_quoted_amount' => 674.00,
        ]);

        DeliveryJob::create([
            'repair_request_id' => $courierCancelled->id,
            'repair_job_id' => $courierJob->id,
            'direction' => 'TO_CUSTOMER',
            'type' => 'REGULAR',
            'status' => 'CANCELLED',
            'pickup_address' => 'Banani, Dhaka',
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
        ]);

        $this->actingAs($owner)
            ->get(route('requests.track', $courierCancelled->id))
            ->assertOk()
            ->assertDontSee('Counter Pickup Code')
            ->assertDontSee('Collect your items in person')
            ->assertDontSee('Pickup Scheduled')
            ->assertDontSee('Out for Delivery');
    }
}
