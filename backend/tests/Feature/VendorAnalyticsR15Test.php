<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminLedgerController;
use App\Http\Controllers\VendorPayoutController;
use App\Models\Bid;
use App\Models\DeliveryAgent;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ShopReview;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class VendorAnalyticsR15Test extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, string $name = 'R15 User'): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill([
            'name' => $name,
            'email' => strtolower($role) . '-' . uniqid() . '@meramot.test',
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'phone' => '017' . random_int(10000000, 99999999),
            'is_email_verified' => true,
            'is_phone_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());
    }

    private function createVendorProfile(string $shopName, bool $isBranched = false, float $commissionRate = 8.0): array
    {
        $vendorUser = $this->createUser('vendor', $shopName . ' Owner');

        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'shop_name' => $shopName,
            'brand_name' => $shopName,
            'is_branched' => $isBranched,
            'business_license_no' => 'TRAD-' . strtoupper(Str::random(6)),
            'nid_number' => (string) random_int(1000000000, 9999999999),
            'verification_status' => 'approved',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_address' => 'Road 11, Banani, Dhaka',
            'categories' => ['IN_SHOP_REPAIR', 'COURIER_PICKUP', 'SPARE_PARTS'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'spare_parts' => true,
            'commission_rate' => $commissionRate,
            'rating' => 0.0,
        ]);

        return [$vendorUser, $profile];
    }

    private function createBranchShop(
        VendorProfile $profile,
        string $name,
        ?string $branchName = null,
        string $area = 'Banani'
    ): RepairShop {
        return RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => $name,
            'slug' => Str::slug($name . '-' . ($branchName ?? 'main')) . '-' . uniqid(),
            'is_branch' => $branchName !== null,
            'branch_name' => $branchName,
            'city' => 'Dhaka',
            'area' => $area,
            'address' => "{$area}, Dhaka",
            'gps_address' => "{$area}, Dhaka",
            'same_as_gps_location' => true,
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'accepts_direct_orders' => true,
            'rating' => 0.0,
            'review_count' => 0,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ]);
    }

    private function createOrderWithJob(
        User $customer,
        RepairShop $shop,
        string $archetype,
        string $jobStatus = 'COMPLETED',
        float $subtotal = 1000.0,
        ?Bid $acceptedBid = null,
        ?\DateTimeInterface $startedAt = null,
        ?\DateTimeInterface $completedAt = null
    ): array {
        $isDirect = $archetype !== 'CUSTOM_REPAIR_BID';
        $reqStatus = $jobStatus === 'COMPLETED' ? RepairRequest::STATUS_COMPLETED : RepairRequest::STATUS_REPAIRING;

        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => $isDirect ? 'DIRECT_SERVICE' : 'MARKETPLACE',
            'order_archetype' => $archetype,
            'requested_shop_id' => $isDirect ? $shop->id : null,
            'selected_bid_id' => $acceptedBid?->id,
            'title' => "{$archetype} Order",
            'description' => "Test order for {$archetype}",
            'device_type' => 'Laptop',
            'brand' => 'Lenovo',
            'model_name' => 'ThinkPad T14',
            'mode' => 'CHECKUP_AND_REPAIR',
            'status' => $reqStatus,
            'pickup_method' => 'IN_SHOP',
            'return_method' => 'IN_SHOP',
            'payment_method' => 'BKASH',
            'quoted_final_amount' => $subtotal,
            'contact_phone' => $customer->phone,
        ]);

        $job = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'accepted_bid_id' => $acceptedBid?->id,
            'status' => $jobStatus,
            'parts_cost' => $subtotal * 0.6,
            'labor_cost' => $subtotal * 0.4,
            'final_quoted_amount' => $subtotal,
            'started_at' => $startedAt,
            'completed_at' => $completedAt,
        ]);

        return [$repairRequest, $job];
    }

    /** @test */
    public function analytics_endpoints_enforce_auth_and_cross_vendor_and_shop_scope_boundaries(): void
    {
        $customer = $this->createUser('customer', 'Analytics Customer');
        $admin = $this->createUser('admin', 'Analytics Admin');
        [$vendorAUser, $profileA] = $this->createVendorProfile('Alpha Tech');
        $shopA = $this->createBranchShop($profileA, 'Alpha Tech');

        [$vendorBUser, $profileB] = $this->createVendorProfile('Beta Tech');
        $shopB = $this->createBranchShop($profileB, 'Beta Tech');

        // Guests receive 401
        $this->getJson("/api/vendors/{$profileA->id}/analytics")->assertStatus(401);
        $this->getJson('/vendor/analytics')->assertStatus(401);
        $this->getJson('/vendor/analytics/export')->assertStatus(401);

        // Customer receives 403
        $this->actingAs($customer)->getJson("/api/vendors/{$profileA->id}/analytics")->assertStatus(403);
        $this->actingAs($customer)->get('/vendor/analytics')->assertStatus(403);
        $this->actingAs($customer)->get('/vendor/analytics/export')->assertStatus(403);

        // Cross-vendor receives 403
        $this->actingAs($vendorBUser)->getJson("/api/vendors/{$profileA->id}/analytics")->assertStatus(403);
        $this->actingAs($vendorBUser)->getJson("/api/vendors/{$profileA->id}/analytics/export")->assertStatus(403);

        // Accessing another vendor's ?shop_id= returns 403
        $this->actingAs($vendorAUser)
            ->getJson("/api/vendors/{$profileA->id}/analytics?shop_id={$shopB->id}")
            ->assertStatus(403);
        $this->actingAs($vendorAUser)
            ->get("/vendor/analytics?shop_id={$shopB->id}")
            ->assertStatus(403);
        $this->actingAs($vendorAUser)
            ->get("/vendor/analytics/export?shop_id={$shopB->id}")
            ->assertStatus(403);

        // Owning vendor & admin succeed cleanly on single-shop scope
        $this->actingAs($vendorAUser)
            ->getJson("/api/vendors/{$profileA->id}/analytics")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.scope.mode', 'single_shop')
            ->assertJsonPath('data.shop_name', 'Alpha Tech');

        $this->actingAs($vendorAUser)
            ->getJson('/vendor/analytics')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.vendor_profile_id', $profileA->id);

        $this->actingAs($admin)
            ->getJson("/api/vendors/{$profileA->id}/analytics")
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    /** @test */
    public function multi_branch_rollup_bid_win_rate_and_model_relationships_work_without_vendor_id_sql_errors(): void
    {
        $customer = $this->createUser('customer', 'Bid Customer');
        [$vendorUser, $profile] = $this->createVendorProfile('Apex MultiBranch', true, 8.0);
        $branchA = $this->createBranchShop($profile, 'Apex MultiBranch', 'Banani Flagship', 'Banani');
        $branchB = $this->createBranchShop($profile, 'Apex MultiBranch', 'Dhanmondi Lab', 'Dhanmondi');

        // Create 5 bids on Branch A: 2 ACCEPTED, 1 ACTIVE, 1 DECLINED, 1 WITHDRAWN => 40.0% win rate
        $reqA1 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'CHECKUP_AND_REPAIR', 'status' => 'ASSIGNED']);
        $reqA2 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'CHECKUP_AND_REPAIR', 'status' => 'ASSIGNED']);
        $reqA3 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'CHECKUP_AND_REPAIR', 'status' => 'BIDDING']);
        $reqA4 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'CHECKUP_AND_REPAIR', 'status' => 'BIDDING']);
        $reqA5 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'CHECKUP_AND_REPAIR', 'status' => 'BIDDING']);

        $bidA1 = Bid::factory()->create(['repair_request_id' => $reqA1->id, 'shop_id' => $branchA->id, 'status' => 'ACCEPTED']);
        Bid::factory()->create(['repair_request_id' => $reqA2->id, 'shop_id' => $branchA->id, 'status' => 'ACCEPTED']);
        Bid::factory()->create(['repair_request_id' => $reqA3->id, 'shop_id' => $branchA->id, 'status' => 'ACTIVE']);
        Bid::factory()->create(['repair_request_id' => $reqA4->id, 'shop_id' => $branchA->id, 'status' => 'DECLINED']);
        Bid::factory()->create(['repair_request_id' => $reqA5->id, 'shop_id' => $branchA->id, 'status' => 'WITHDRAWN']);

        // Create 3 bids on Branch B: 1 ACCEPTED, 2 ACTIVE => 33.33% win rate
        $reqB1 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'DIRECT_REPAIR', 'status' => 'ASSIGNED']);
        $reqB2 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'DIRECT_REPAIR', 'status' => 'BIDDING']);
        $reqB3 = RepairRequest::factory()->create(['customer_id' => $customer->id, 'mode' => 'DIRECT_REPAIR', 'status' => 'BIDDING']);

        Bid::factory()->create(['repair_request_id' => $reqB1->id, 'shop_id' => $branchB->id, 'status' => 'ACCEPTED']);
        Bid::factory()->create(['repair_request_id' => $reqB2->id, 'shop_id' => $branchB->id, 'status' => 'ACTIVE']);
        Bid::factory()->create(['repair_request_id' => $reqB3->id, 'shop_id' => $branchB->id, 'status' => 'ACTIVE']);

        // Verify VendorProfile::bids() hasManyThrough works without bids.vendor_id SQL error
        $this->assertSame(8, $profile->bids()->count());
        $this->assertSame($profile->id, $bidA1->shop->vendor_profile_id);

        // Multi-branch rollup (?shop_id=all): 3 / 8 = 37.5%
        $rollup = $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics?shop_id=all")
            ->assertOk()
            ->assertJsonPath('data.scope.mode', 'multi_branch_rollup')
            ->assertJsonPath('data.scope.branch_count', 2)
            ->assertJsonPath('data.total_bids_submitted', 8)
            ->assertJsonPath('data.accepted_jobs', 3)
            ->assertJsonPath('data.bidding.active_bids', 3)
            ->assertJsonPath('data.bidding.declined_bids', 1)
            ->assertJsonPath('data.bidding.withdrawn_bids', 1)
            ->json('data');

        $this->assertEqualsWithDelta(37.5, (float) $rollup['bidding_win_rate_percentage'], 0.01);
        $this->assertCount(2, $rollup['branch_rollup']);

        // Single-branch drilldown (?shop_id=branchA): 2 / 5 = 40.0%
        $branchAResponse = $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics?shop_id={$branchA->id}")
            ->assertOk()
            ->assertJsonPath('data.scope.mode', 'single_branch')
            ->assertJsonPath('data.scope.selected_shop_id', (int) $branchA->id)
            ->assertJsonPath('data.total_bids_submitted', 5)
            ->assertJsonPath('data.accepted_jobs', 2)
            ->json('data');

        $this->assertEqualsWithDelta(40.0, (float) $branchAResponse['bidding_win_rate_percentage'], 0.01);
    }

    /** @test */
    public function analytics_separates_period_metrics_from_lifetime_escrow_and_computes_counter_cash_offsets(): void
    {
        $customer = $this->createUser('customer', 'Finance Customer');
        [$vendorUser, $profile] = $this->createVendorProfile('Ledger Analytics Shop', false, 8.0);
        $shop = $this->createBranchShop($profile, 'Ledger Analytics Shop');

        $recentAt = now()->subDays(2);
        $oldAt = now()->subDays(45);

        // 1. Recent Online Order (2 days ago): subtotal 2000, 8% comm 160, inflow 2160
        [$reqRecentOnline, $jobRecentOnline] = $this->createOrderWithJob(
            $customer,
            $shop,
            'DIRECT_SERVICE_PACKAGE',
            'COMPLETED',
            2000.0,
            null,
            $recentAt->copy()->subHours(10),
            $recentAt
        );
        $invRecentOnline = Invoice::create([
            'repair_request_id' => $reqRecentOnline->id,
            'repair_job_id' => $jobRecentOnline->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-R15-ONL-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 2000.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 160.00,
            'total_amount' => 2160.00,
            'issued_at' => $recentAt,
            'due_at' => $recentAt,
            'paid_at' => $recentAt,
        ]);
        $payRecentOnline = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $reqRecentOnline->id,
            'invoice_id' => $invRecentOnline->id,
            'amount' => 2160.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => $recentAt,
            'transaction_reference' => 'MRM-R15-ONL-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleOrderWithCommission(2000.00, $shop->id, $payRecentOnline->id, $invRecentOnline->id, 0.08, 'Recent online order');
        DB::table('financial_ledgers')
            ->where('payment_id', $payRecentOnline->id)
            ->update(['effective_at' => $recentAt, 'created_at' => $recentAt]);

        // 2. Recent Counter-Cash Order (2 days ago): subtotal 1000, 8% counter-cash commission offset 80
        [$reqRecentCash, $jobRecentCash] = $this->createOrderWithJob(
            $customer,
            $shop,
            'SPARE_PART_RETAIL',
            'COMPLETED',
            1000.0,
            null,
            $recentAt->copy()->subHours(5),
            $recentAt
        );
        $reqRecentCash->update(['payment_method' => 'CASH', 'pickup_method' => 'NONE', 'return_method' => 'IN_SHOP']);
        $invRecentCash = Invoice::create([
            'repair_request_id' => $reqRecentCash->id,
            'repair_job_id' => $jobRecentCash->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-R15-CSH-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 1000.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 80.00,
            'total_amount' => 1080.00,
            'issued_at' => $recentAt,
            'due_at' => $recentAt,
            'paid_at' => $recentAt,
        ]);
        $payRecentCash = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $reqRecentCash->id,
            'invoice_id' => $invRecentCash->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PAID',
            'paid_at' => $recentAt,
            'transaction_reference' => 'MRM-R15-CSH-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleCounterCashCommission(1000.00, $shop->id, $payRecentCash->id, $invRecentCash->id, 0.08, 'Recent counter cash');
        DB::table('financial_ledgers')
            ->where('payment_id', $payRecentCash->id)
            ->update(['effective_at' => $recentAt, 'created_at' => $recentAt]);

        // 3. Old Online Order (45 days ago): subtotal 5000, 8% comm 400, inflow 5400
        [$reqOldOnline, $jobOldOnline] = $this->createOrderWithJob(
            $customer,
            $shop,
            'SPARE_PART_WITH_INSTALL',
            'COMPLETED',
            5000.0,
            null,
            $oldAt->copy()->subHours(8),
            $oldAt
        );
        $invOldOnline = Invoice::create([
            'repair_request_id' => $reqOldOnline->id,
            'repair_job_id' => $jobOldOnline->id,
            'shop_id' => $shop->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-R15-OLD-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 5000.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 400.00,
            'total_amount' => 5400.00,
            'issued_at' => $oldAt,
            'due_at' => $oldAt,
            'paid_at' => $oldAt,
        ]);
        $payOldOnline = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $reqOldOnline->id,
            'invoice_id' => $invOldOnline->id,
            'amount' => 5400.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => $oldAt,
            'transaction_reference' => 'MRM-R15-OLD-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleOrderWithCommission(5000.00, $shop->id, $payOldOnline->id, $invOldOnline->id, 0.08, 'Old online order');
        DB::table('financial_ledgers')
            ->where('payment_id', $payOldOnline->id)
            ->update(['effective_at' => $oldAt, 'created_at' => $oldAt]);

        // 4. Paid Vendor Payout of 500 BDT (valid CHECK entry_type VENDOR_PAYOUT / DEBIT)
        $payout = VendorPayout::create([
            'shop_id' => $shop->id,
            'amount' => 500.00,
            'currency' => 'BDT',
            'payout_method' => 'BKASH',
            'payout_account' => '01711111111',
            'status' => 'PAID',
            'reference_code' => 'PO-R15-' . strtoupper(Str::random(5)),
            'paid_at' => $recentAt,
        ]);
        FinancialLedger::create([
            'shop_id' => $shop->id,
            'vendor_payout_id' => $payout->id,
            'entry_type' => 'VENDOR_PAYOUT',
            'direction' => 'DEBIT',
            'amount' => 500.00,
            'currency' => 'BDT',
            'description' => 'Disbursed payout to vendor',
            'effective_at' => $recentAt,
        ]);

        // Check ?period=7d: excludes 45d-ago order from period_revenue, while lifetime_escrow keeps ALL-TIME balances
        $res7d = $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics?period=7d")
            ->assertOk()
            ->assertJsonPath('data.scope.period', '7d')
            ->json('data.financials');

        $this->assertEqualsWithDelta(3000.0, (float) $res7d['period_revenue'], 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $res7d['period_counter_cash_gross'], 0.01);
        $this->assertEqualsWithDelta(80.0, (float) $res7d['period_counter_cash_commission_offset'], 0.01);
        $this->assertEqualsWithDelta(2920.0, (float) $res7d['period_net_earnings_after_offsets'], 0.01);

        // Lifetime escrow must remain unaffected by ?period=7d
        $this->assertEqualsWithDelta(7560.0, (float) $res7d['lifetime_escrow']['gross_inflow'], 0.01);
        $this->assertEqualsWithDelta(7000.0, (float) $res7d['lifetime_escrow']['net_allocated'], 0.01);
        $this->assertEqualsWithDelta(80.0, (float) $res7d['lifetime_escrow']['counter_cash_commission_offset'], 0.01);
        $this->assertEqualsWithDelta(500.0, (float) $res7d['lifetime_escrow']['paid_out'], 0.01);
        $this->assertEqualsWithDelta(6420.0, (float) $res7d['lifetime_escrow']['unsettled_balance'], 0.01);
        $this->assertEqualsWithDelta(6420.0, (float) $res7d['lifetime_escrow']['available_to_request'], 0.01);

        // Check ?period=30d vs ?period=all
        $res30d = $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics?period=30d")
            ->assertOk()
            ->json('data.financials');
        $this->assertEqualsWithDelta(3000.0, (float) $res30d['period_revenue'], 0.01);

        $resAll = $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics?period=all")
            ->assertOk()
            ->json('data.financials');
        $this->assertEqualsWithDelta(8000.0, (float) $resAll['period_revenue'], 0.01);
        $this->assertEqualsWithDelta(7920.0, (float) $resAll['period_net_earnings_after_offsets'], 0.01);
    }

    /** @test */
    public function analytics_computes_all_four_archetypes_sla_turnaround_ratings_csv_sanitization_and_dashboard_render(): void
    {
        $customerA = $this->createUser('customer', 'Customer A');
        $customerB = $this->createUser('customer', 'Customer B');
        $customerC = $this->createUser('customer', 'Customer C');
        $customerD = $this->createUser('customer', 'Customer D');
        $customerE = $this->createUser('customer', 'Customer E');

        // Include formula-injection payload in shop_name to verify CSV cell sanitization
        [$vendorUser, $profile] = $this->createVendorProfile('=SUM(A1:A10)', true, 8.0);
        $shop = $this->createBranchShop($profile, '=SUM(A1:A10)', 'Banani Main', 'Banani');

        // Seed all 4 order archetypes + SLA turnaround timings:
        // Job 1 (CUSTOM_REPAIR_BID): Bid SLA = 2 days (48h), actual = 24h => ON TIME
        $customReq = RepairRequest::factory()->create([
            'customer_id' => $customerA->id,
            'mode' => 'CHECKUP_AND_REPAIR',
            'status' => 'COMPLETED',
            'order_archetype' => 'CUSTOM_REPAIR_BID',
        ]);
        $bid1 = Bid::factory()->create([
            'repair_request_id' => $customReq->id,
            'shop_id' => $shop->id,
            'proposed_cost' => 3000.00,
            'estimated_days' => 2,
            'status' => 'ACCEPTED',
        ]);
        $customReq->update(['selected_bid_id' => $bid1->id]);
        $job1 = RepairJob::create([
            'repair_request_id' => $customReq->id,
            'shop_id' => $shop->id,
            'accepted_bid_id' => $bid1->id,
            'status' => 'COMPLETED',
            'final_quoted_amount' => 3000.00,
            'started_at' => now()->subHours(30),
            'completed_at' => now()->subHours(6), // 24h
        ]);

        // Job 2 (CUSTOM_REPAIR_BID): Bid SLA = 1 day (24h), actual = 48h => LATE
        $customReq2 = RepairRequest::factory()->create([
            'customer_id' => $customerB->id,
            'mode' => 'DIRECT_REPAIR',
            'status' => 'COMPLETED',
            'order_archetype' => 'CUSTOM_REPAIR_BID',
        ]);
        $bid2 = Bid::factory()->create([
            'repair_request_id' => $customReq2->id,
            'shop_id' => $shop->id,
            'proposed_cost' => 2000.00,
            'estimated_days' => 1,
            'status' => 'ACCEPTED',
        ]);
        $customReq2->update(['selected_bid_id' => $bid2->id]);
        RepairJob::create([
            'repair_request_id' => $customReq2->id,
            'shop_id' => $shop->id,
            'accepted_bid_id' => $bid2->id,
            'status' => 'COMPLETED',
            'final_quoted_amount' => 2000.00,
            'started_at' => now()->subHours(50),
            'completed_at' => now()->subHours(2), // 48h
        ]);

        // Archetypes 2, 3, 4:
        $this->createOrderWithJob($customerC, $shop, 'SPARE_PART_RETAIL', 'COMPLETED', 800.0, null, now()->subHours(12), now());
        $this->createOrderWithJob($customerD, $shop, 'SPARE_PART_WITH_INSTALL', 'COMPLETED', 1500.0, null, now()->subHours(12), now());
        $this->createOrderWithJob($customerE, $shop, 'DIRECT_SERVICE_PACKAGE', 'REPAIRING', 1200.0, null, now()->subHours(4), null);

        // Seed visible ShopReviews (5, 5, 4, 2 => avg 4.0) + 1 hidden 1-star review
        ShopReview::create(['repair_shop_id' => $shop->id, 'customer_id' => $customerA->id, 'repair_request_id' => $customReq->id, 'rating' => 5, 'is_hidden' => false]);
        ShopReview::create(['repair_shop_id' => $shop->id, 'customer_id' => $customerB->id, 'repair_request_id' => $customReq2->id, 'rating' => 5, 'is_hidden' => false]);
        ShopReview::create(['repair_shop_id' => $shop->id, 'customer_id' => $customerC->id, 'rating' => 4, 'is_hidden' => false]);
        ShopReview::create(['repair_shop_id' => $shop->id, 'customer_id' => $customerD->id, 'rating' => 2, 'is_hidden' => false]);
        ShopReview::create(['repair_shop_id' => $shop->id, 'customer_id' => $customerE->id, 'rating' => 1, 'is_hidden' => true]);

        $data = $this->actingAs($vendorUser)
            ->getJson("/api/vendors/{$profile->id}/analytics")
            ->assertOk()
            ->json('data');

        // All 4 archetypes present with exact counts
        $byArchetype = collect($data['archetype_breakdown'])->keyBy('archetype');
        $this->assertSame(['SPARE_PART_RETAIL', 'SPARE_PART_WITH_INSTALL', 'DIRECT_SERVICE_PACKAGE', 'CUSTOM_REPAIR_BID'], $byArchetype->keys()->all());
        $this->assertSame(1, (int) $byArchetype['SPARE_PART_RETAIL']['total_orders']);
        $this->assertSame(1, (int) $byArchetype['SPARE_PART_WITH_INSTALL']['total_orders']);
        $this->assertSame(1, (int) $byArchetype['DIRECT_SERVICE_PACKAGE']['total_orders']);
        $this->assertSame(2, (int) $byArchetype['CUSTOM_REPAIR_BID']['total_orders']);

        // Turnaround & SLA
        $this->assertSame(4, (int) $data['turnaround_sla']['completed_jobs']);
        $this->assertSame(1, (int) $data['turnaround_sla']['active_jobs']);
        $this->assertSame(2, (int) $data['turnaround_sla']['sla_evaluated_jobs']);
        $this->assertSame(1, (int) $data['turnaround_sla']['sla_on_time_jobs']);
        $this->assertEqualsWithDelta(50.0, (float) $data['turnaround_sla']['sla_compliance_pct'], 0.01);
        $this->assertGreaterThan(0.0, (float) $data['turnaround_sla']['avg_turnaround_hours']);

        // Ratings breakdown (excludes hidden 1-star review)
        $this->assertSame(4, (int) $data['ratings']['total_reviews']);
        $this->assertEqualsWithDelta(4.0, (float) $data['ratings']['average_rating'], 0.01);
        $this->assertSame(2, (int) $data['ratings']['star_distribution']['5']);
        $this->assertSame(1, (int) $data['ratings']['star_distribution']['4']);
        $this->assertSame(0, (int) $data['ratings']['star_distribution']['3']);
        $this->assertSame(1, (int) $data['ratings']['star_distribution']['2']);
        $this->assertSame(0, (int) $data['ratings']['star_distribution']['1']);

        // CSV Export & formula-injection sanitization
        $csvRes = $this->actingAs($vendorUser)
            ->get('/vendor/analytics/export?shop_id=all&period=all')
            ->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $csvRes->headers->get('Content-Disposition'));

        $csvBody = $csvRes->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            ? $csvRes->streamedContent()
            : (string) $csvRes->getContent();
        $this->assertStringContainsString('SPARE_PART_RETAIL', $csvBody);
        $this->assertStringContainsString('CUSTOM_REPAIR_BID', $csvBody);
        $this->assertStringContainsString("'=SUM(A1:A10)", $csvBody);
        $this->assertDoesNotMatchRegularExpression('/(^|,|")=SUM\(A1:A10\)/', $csvBody);

        // Vendor dashboard renders R15 analytics cleanly with HTTP 200
        $this->actingAs($vendorUser)
            ->get('/vendor/dashboard?shop_id=all')
            ->assertStatus(200)
            ->assertSee('/vendor/analytics/export', false)
            ->assertSee('Spare Parts Retail')
            ->assertSee('Custom Repair Bid');
    }

    /** @test */
    public function gate_two_audit_guards_invalid_vendor_id_404_web_guest_401_and_onboarding_role_restrictions_403(): void
    {
        $admin = $this->createUser('admin', 'Audit Admin');
        $riderUser = $this->createUser('delivery_agent', 'Audit Rider');
        DeliveryAgent::create([
            'user_id' => $riderUser->id,
            'applicant_name' => $riderUser->name,
            'applicant_phone' => $riderUser->phone,
            'personal_email' => $riderUser->email,
            'company_email' => 'audit-rider-' . uniqid() . '@meramot.demo',
            'nid_number' => '1995111222333',
            'vehicle_type' => 'Motorcycle',
            'license_number' => 'DH-998877',
            'registration_status' => 'APPROVED',
            'status' => 'AVAILABLE',
            'is_active' => true,
        ]);

        [$approvedVendorUser, $approvedProfile] = $this->createVendorProfile('Approved Onboarding Shop');
        $this->createBranchShop($approvedProfile, 'Approved Onboarding Shop');

        // 1. Non-numeric / invalid vendor ID returns 404 JSON (never 500)
        $this->actingAs($approvedVendorUser)
            ->getJson('/api/vendors/invalid/analytics')
            ->assertStatus(404);
        $this->actingAs($admin)
            ->getJson('/api/vendors/invalid/analytics')
            ->assertStatus(404);

        // 2. Guest GET /vendor/analytics without Accept: application/json returns 401 JSON (never 302)
        auth()->forgetGuards();
        session()->flush();
        $this->get('/vendor/analytics')
            ->assertStatus(401)
            ->assertJsonStructure(['message']);

        // 3. POST /api/vendors/onboarding rejects authenticated admin, delivery_agent, and already-approved vendor (403)
        $onboardingPayload = [
            'owner_name' => 'Test Owner',
            'owner_email' => 'new-owner-' . uniqid() . '@meramot.test',
            'owner_phone' => '01712345678',
            'password' => 'Password123!',
            'shop_name' => 'Unauthorized Onboarding Shop',
            'business_license_no' => 'TRAD-998811',
            'nid_number' => '1994123456789',
            'gps_address' => 'Banani, Dhaka',
            'same_as_gps_location' => true,
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Laptop'],
            'accept_warranty_agreement' => true,
        ];

        $this->actingAs($admin)->postJson('/api/vendors/onboarding', $onboardingPayload)->assertStatus(403);
        $this->actingAs($riderUser)->postJson('/api/vendors/onboarding', $onboardingPayload)->assertStatus(403);
        $this->actingAs($approvedVendorUser)->postJson('/api/vendors/onboarding', $onboardingPayload)->assertStatus(403);
    }

    /** @test */
    public function gate_two_refund_clawback_auto_settle_counter_cash_offset_hold_split_and_90d_trend_regressions(): void
    {
        $admin = $this->createUser('admin', 'Ledger Admin');
        $customer = $this->createUser('customer', 'Regression Customer');

        // 1. Settled online SPARE_PART_RETAIL return writes non-null vendor_net_amount clawback & reduces escrow balance
        [$vendorUser1, $profile1] = $this->createVendorProfile('Return Clawback Shop', false, 8.0);
        $shop1 = $this->createBranchShop($profile1, 'Return Clawback Shop');
        $part = SparePartListing::create([
            'shop_id' => $shop1->id,
            'vendor_profile_id' => $profile1->id,
            'slug' => 'clawback-part-' . uniqid(),
            'product_group_key' => 'clawback-part',
            'sku' => 'SKU-CB-' . strtoupper(Str::random(5)),
            'title' => 'Clawback Test Display',
            'part_category' => 'Display & Touch',
            'brand' => 'Samsung',
            'compatible_model' => 'Galaxy A54',
            'condition_label' => 'Brand New',
            'base_price' => 1000.00,
            'assembly_fee' => 0.00,
            'warranty_days' => 30,
            'stock_quantity' => 5,
            'sold_count' => 1,
            'returned_count' => 0,
            'handling_hours' => 2,
            'is_active' => true,
        ]);

        $retReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'SPARE_PART_RETAIL',
            'requested_shop_id' => $shop1->id,
            'title' => $part->title,
            'description' => 'Settled spare part order for return clawback test.',
            'device_type' => 'Spare Part',
            'brand' => 'Samsung',
            'model_name' => 'Galaxy A54',
            'mode' => 'DIRECT_REPAIR',
            'status' => RepairRequest::STATUS_COMPLETED,
            'pickup_method' => 'NONE',
            'return_method' => 'IN_SHOP',
            'payment_method' => 'BKASH',
            'quoted_final_amount' => 1080.00,
            'contact_phone' => $customer->phone,
        ]);
        $retJob = RepairJob::create([
            'repair_request_id' => $retReq->id,
            'shop_id' => $shop1->id,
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
        $retInv = Invoice::create([
            'repair_request_id' => $retReq->id,
            'repair_job_id' => $retJob->id,
            'shop_id' => $shop1->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-CB-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 1000.00,
            'delivery_amount' => 0.00,
            'discount_amount' => 0.00,
            'commission_amount' => 80.00,
            'total_amount' => 1080.00,
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);
        $retPay = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $retReq->id,
            'invoice_id' => $retInv->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-CB-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleOrderWithCommission(1000.00, $shop1->id, $retPay->id, $retInv->id, 0.08, 'Settled before return');

        $beforeReturnSummary = VendorPayoutController::computeShopEscrowSummary([$shop1->id]);
        $this->assertEqualsWithDelta(1000.0, $beforeReturnSummary['available_to_request'], 0.01);

        $this->actingAs($customer)
            ->postJson(route('requests.return-parts', $retReq->id), ['reason' => 'Wrong model'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $refundEscrow = DB::table('escrow_ledgers')
            ->where('payment_id', $retPay->id)
            ->where('action', 'REFUND')
            ->first();
        $this->assertNotNull($refundEscrow);
        $this->assertNotNull($refundEscrow->vendor_net_amount);
        $this->assertEqualsWithDelta(1000.0, (float) $refundEscrow->vendor_net_amount, 0.01);

        $afterReturnSummary = VendorPayoutController::computeShopEscrowSummary([$shop1->id]);
        $this->assertEqualsWithDelta(0.0, $afterReturnSummary['unsettled_balance'], 0.01);
        $this->assertEqualsWithDelta(0.0, $afterReturnSummary['available_to_request'], 0.01);

        // 2. autoSettleBatch() and countUnsettledShops() deduct counter-cash ADJUSTMENT DEBIT offsets
        [, $profile2] = $this->createVendorProfile('AutoSettle Offset Shop', false, 8.0);
        $shop2 = $this->createBranchShop($profile2, 'AutoSettle Offset Shop');

        $onlinePay2 = PaymentTransaction::create([
            'user_id' => $customer->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-AS-ONL-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleOrderWithCommission(1000.00, $shop2->id, $onlinePay2->id, null, 0.08, 'Online order');

        $cashPay2 = PaymentTransaction::create([
            'user_id' => $customer->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-AS-CSH-' . strtoupper(Str::random(5)),
        ]);
        $cashInv2 = Invoice::create([
            'shop_id' => $shop2->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-AS-CSH-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 1000.00,
            'commission_amount' => 80.00,
            'total_amount' => 1080.00,
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);
        AdminLedgerController::settleCounterCashCommission(1000.00, $shop2->id, $cashPay2->id, $cashInv2->id, 0.08, 'Counter cash offset');

        // Shop with VENDOR_EARNING fully offset by counter-cash ADJUSTMENT DEBIT must NOT count as unsettled
        [, $profile3] = $this->createVendorProfile('Zero After Offset Shop', false, 8.0);
        $shop3 = $this->createBranchShop($profile3, 'Zero After Offset Shop');
        $onlinePay3 = PaymentTransaction::create([
            'user_id' => $customer->id,
            'amount' => 108.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-Z-ONL-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleOrderWithCommission(80.00, $shop3->id, $onlinePay3->id, null, 0.08, 'Small online order');
        $cashPay3 = PaymentTransaction::create([
            'user_id' => $customer->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'CASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-Z-CSH-' . strtoupper(Str::random(5)),
        ]);
        $cashInv3 = Invoice::create([
            'shop_id' => $shop3->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-Z-CSH-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 1000.00,
            'commission_amount' => 80.00,
            'total_amount' => 1080.00,
            'issued_at' => now(),
            'due_at' => now(),
            'paid_at' => now(),
        ]);
        AdminLedgerController::settleCounterCashCommission(1000.00, $shop3->id, $cashPay3->id, $cashInv3->id, 0.08, 'Full offset');

        $this->assertSame(1, AdminLedgerController::countUnsettledShops());

        $this->actingAs($admin)
            ->post(route('admin.financial-overview.auto-settle'))
            ->assertRedirect(route('admin.financial-overview'));

        $shop2Payout = VendorPayout::where('shop_id', $shop2->id)->where('status', 'PAID')->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(920.0, (float) $shop2Payout->amount, 0.01);
        $this->assertSame(0, AdminLedgerController::countUnsettledShops());

        // 3. computeRefundSplit() returns 0 vendor clawback when payment is still in HOLD (no VENDOR_EARNING)
        $holdPayment = PaymentTransaction::create([
            'user_id' => $customer->id,
            'amount' => 1080.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => now(),
            'transaction_reference' => 'MRM-HOLD-' . strtoupper(Str::random(5)),
        ]);
        DB::table('escrow_ledgers')->insert([
            'payment_id' => $holdPayment->id,
            'customer_user_id' => $customer->id,
            'vendor_user_id' => $vendorUser1->id,
            'amount' => 1080.00,
            'gross_amount' => 1080.00,
            'platform_commission_amount' => 80.00,
            'vendor_net_amount' => 1000.00,
            'action' => 'HOLD',
            'note' => 'Still in escrow HOLD',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $holdSplit = AdminLedgerController::computeRefundSplit($holdPayment, 1080.00, $shop1->id);
        $this->assertEqualsWithDelta(0.0, (float) $holdSplit['vendor_clawback'], 0.01);

        // 4. period=90d includes 70-day-old revenue in earnings_trend, and full-refunded orders never drive period_net negative
        [$vendorUser4, $profile4] = $this->createVendorProfile('90d Trend Shop', false, 8.0);
        $shop4 = $this->createBranchShop($profile4, '90d Trend Shop');

        $seventyDaysAgo = now()->subDays(70);
        [$req70, $job70] = $this->createOrderWithJob($customer, $shop4, 'DIRECT_SERVICE_PACKAGE', 'COMPLETED', 1500.0, null, $seventyDaysAgo->copy()->subHours(4), $seventyDaysAgo);
        $inv70 = Invoice::create([
            'repair_request_id' => $req70->id,
            'repair_job_id' => $job70->id,
            'shop_id' => $shop4->id,
            'type' => 'FINAL',
            'status' => 'PAID',
            'invoice_number' => 'INV-90D-' . strtoupper(Str::random(5)),
            'subtotal_amount' => 1500.00,
            'commission_amount' => 120.00,
            'total_amount' => 1620.00,
            'issued_at' => $seventyDaysAgo,
            'due_at' => $seventyDaysAgo,
            'paid_at' => $seventyDaysAgo,
        ]);
        $pay70 = PaymentTransaction::create([
            'user_id' => $customer->id,
            'repair_request_id' => $req70->id,
            'invoice_id' => $inv70->id,
            'amount' => 1620.00,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PAID',
            'paid_at' => $seventyDaysAgo,
            'transaction_reference' => 'MRM-90D-' . strtoupper(Str::random(5)),
        ]);
        AdminLedgerController::settleOrderWithCommission(1500.00, $shop4->id, $pay70->id, $inv70->id, 0.08, '70 days ago order');
        DB::table('financial_ledgers')
            ->where('payment_id', $pay70->id)
            ->update(['effective_at' => $seventyDaysAgo, 'created_at' => $seventyDaysAgo]);

        $trend90d = $this->actingAs($vendorUser4)
            ->getJson("/api/vendors/{$profile4->id}/analytics?period=90d")
            ->assertOk()
            ->json('data');

        $this->assertEqualsWithDelta(1500.0, (float) $trend90d['earnings_trend']['total_earning'], 0.01);

        // Full-refunded recent order must NOT drive period_net_earnings_after_offsets negative
        $res1AfterReturn = $this->actingAs($vendorUser1)
            ->getJson("/api/vendors/{$profile1->id}/analytics?period=7d")
            ->assertOk()
            ->json('data.financials');

        $this->assertGreaterThanOrEqual(0.0, (float) $res1AfterReturn['period_net_earnings_after_offsets']);
    }
}
