<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\LocationLog;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\RiderChatMessage;
use App\Models\RiderEarnings;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use App\Services\DeliveryLifecycleService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class NafiulBugReportAuditTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, string $name = 'Test User', array $overrides = []): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill(array_merge([
            'name' => $name,
            'username' => strtolower($role) . '_' . Str::lower(Str::random(8)),
            'email' => strtolower($role) . '.' . Str::lower(Str::random(8)) . '@meramot.test',
            'phone' => '017' . random_int(10000000, 99999999),
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'status' => 'active',
            'is_active' => true,
            'is_email_verified' => true,
            'is_phone_verified' => true,
        ], $overrides))->save());
    }

    private function createApprovedCourier(
        string $name = 'Rahim Courier',
        ?string $nid = null,
        ?string $personalEmail = null,
        ?string $companyEmail = null
    ): array {
        $suffix = Str::lower(Str::random(6));
        $compEmail = $companyEmail ?? "rider.{$suffix}@meramotbd.com";
        $persEmail = $personalEmail ?? "rider.{$suffix}@gmail.com";
        $nidNumber = $nid ?? ('1996' . random_int(100000000, 999999999));

        $user = $this->createUser('delivery_agent', $name, [
            'email' => $compEmail,
        ]);

        $agent = DeliveryAgent::create([
            'user_id' => $user->id,
            'applicant_name' => $name,
            'applicant_phone' => $user->phone,
            'personal_email' => $persEmail,
            'company_email' => $compEmail,
            'nid_number' => $nidNumber,
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-' . random_int(100000, 999999) . '-M',
            'registration_status' => 'APPROVED',
            'status' => 'AVAILABLE',
            'is_active' => true,
            'approved_at' => now(),
            'current_latitude' => 23.7808,
            'current_longitude' => 90.4042,
        ]);

        return [$user, $agent];
    }

    private function createVendorWithShop(string $shopName = 'Banani Tech Workshop', array $shopOverrides = []): array
    {
        $vendorUser = $this->createUser('vendor', $shopName . ' Owner');

        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'business_email' => $vendorUser->email,
            'phone' => $vendorUser->phone,
            'shop_name' => $shopName,
            'brand_name' => $shopName,
            'business_license_no' => 'TRAD-' . strtoupper(Str::random(6)),
            'nid_number' => (string) random_int(1000000000, 9999999999),
            'verification_status' => 'approved',
            'shop_address' => 'Road 11, Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_setup_completed' => true,
        ]);

        $shop = RepairShop::factory()->create(array_merge([
            'vendor_profile_id' => $profile->id,
            'name' => $shopName,
            'address' => 'Road 11, Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ], $shopOverrides));

        return [$vendorUser, $profile, $shop];
    }

    private function createRepairOrderWithDeliveryJob(
        User $customer,
        ?RepairShop $shop = null,
        ?DeliveryAgent $agent = null,
        array $reqOverrides = [],
        array $jobOverrides = [],
        bool $createRepairJob = true
    ): array {
        $repairRequest = RepairRequest::factory()->create(array_merge([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop?->id,
            'title' => 'Device Repair Order ' . Str::upper(Str::random(4)),
            'status' => 'PICKUP_SCHEDULED',
            'pickup_address' => 'House 12, Road 4, Banani, Dhaka',
            'dropoff_address' => 'Road 11, Banani, Dhaka',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
        ], $reqOverrides));

        $repairJob = null;
        if ($createRepairJob && $shop) {
            $repairJob = RepairJob::create([
                'repair_request_id' => $repairRequest->id,
                'shop_id' => $shop->id,
                'status' => 'PICKUP_SCHEDULED',
                'final_quoted_amount' => 2500.00,
            ]);
        }

        $deliveryJob = DeliveryJob::create(array_merge([
            'repair_request_id' => $repairRequest->id,
            'repair_job_id' => $repairJob?->id,
            'delivery_agent_id' => $agent?->id,
            'direction' => 'TO_SHOP',
            'type' => 'REGULAR',
            'status' => $agent ? 'SCHEDULED' : 'PENDING',
            'tracking_code' => 'MRM-' . strtoupper(Str::random(7)),
            'rider_name' => $agent?->applicant_name,
            'rider_phone' => $agent?->applicant_phone,
            'pickup_address' => 'House 12, Road 4, Banani, Dhaka',
            'dropoff_address' => $shop?->address ?? 'Road 11, Banani, Dhaka',
            'pickup_otp' => '1234',
            'dropoff_otp' => '5678',
            'fee' => 120.00,
        ], $jobOverrides));

        return [$repairRequest, $repairJob, $deliveryJob];
    }

    private function fakePngUpload(string $filename = 'doc.png'): UploadedFile
    {
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );

        return UploadedFile::fake()->createWithContent($filename, $pngBytes);
    }

    /** @test */
    public function bug_1_and_21_job_queue_shows_exact_completed_count_paginates_and_reflects_actual_fee_statuses(): void
    {
        $customer = $this->createUser('customer', 'Customer One');
        [, , $shop] = $this->createVendorWithShop('Dhaka Repair Hub');
        [$riderUser, $agent] = $this->createApprovedCourier('Kamal Rider');

        $payoutStatuses = ['settled', 'requested', 'unpaid'];
        $jobIds = [];

        for ($i = 1; $i <= 20; $i++) {
            [, , $job] = $this->createRepairOrderWithDeliveryJob(
                $customer,
                $shop,
                $agent,
                ['status' => 'COMPLETED'],
                [
                    'status' => 'DELIVERED',
                    'tracking_code' => sprintf('MRM-DONE-%02d', $i),
                    'fee' => 100.00,
                    'delivered_at' => now()->subMinutes(25 - $i),
                ]
            );
            $jobIds[] = $job->id;

            RiderEarnings::create([
                'delivery_agent_id' => $agent->id,
                'delivery_job_id' => $job->id,
                'trip_fee' => 100.00,
                'bonus_amount' => 0.00,
                'total_earned' => 100.00,
                'payout_status' => $payoutStatuses[($i - 1) % 3],
            ]);
        }

        // Bug #1: Job Queue KPI & tab label show exact count (20), not truncated 15
        $allQueue = $this->actingAs($riderUser)->get('/delivery/jobs-queue');
        $allQueue->assertStatus(200);
        $allQueue->assertSee('Completed (20)');
        $allQueue->assertSee('20 Total');
        $allQueue->assertSee('View all 20 completed trips');

        // JSON API reports un-capped completed_total_count
        $jsonResp = $this->actingAs($riderUser)->getJson('/delivery/jobs-queue?tab=completed');
        $jsonResp->assertStatus(200)
            ->assertJsonPath('completed_total_count', 20);

        // Bug #1: tab=completed paginates 15 per page (page 1 = 15, page 2 = 5)
        $page1 = $this->actingAs($riderUser)->get('/delivery/jobs-queue?tab=completed');
        $page1->assertStatus(200);
        $page1Jobs = $page1->viewData('completedJobs');
        $this->assertSame(15, $page1Jobs->count());
        $this->assertSame(20, $page1Jobs->total());

        $page2 = $this->actingAs($riderUser)->get('/delivery/jobs-queue?tab=completed&completed_page=2');
        $page2->assertStatus(200);
        $this->assertSame(5, $page2->viewData('completedJobs')->count());

        // Bug #21: Completed tab reflects Unpaid / Requested / Settled accurately instead of claiming all settled
        $page1->assertSee('Fee: Unpaid');
        $page1->assertSee('Fee: Requested');
        $page1->assertSee('Fee: Settled');
        $page1->assertSee('7 settled, 7 requested, 6 unpaid');
        $page1->assertDontSee('Verified deliveries with settled rider trip fees.');
    }

    /** @test */
    public function bug_2_job_queue_search_matches_workshop_name_via_repair_job_and_requested_shop(): void
    {
        $customer = $this->createUser('customer', 'Customer Two');
        [, , $proTechJobShop] = $this->createVendorWithShop('ProTech Mobile Care');
        [, , $proTechReqShop] = $this->createVendorWithShop('ProTech Laptop Hub');
        [, , $otherShop] = $this->createVendorWithShop('GreenFix Electronics');
        [$riderUser] = $this->createApprovedCourier('Search Rider');

        // 1. Linked via repairJob.shop (requested_shop_id = null)
        [, , $viaRepairJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $proTechJobShop,
            null,
            ['requested_shop_id' => null, 'status' => 'ASSIGNED', 'title' => 'Phone Display Repair'],
            ['tracking_code' => 'MRM-PROTECH-RJ', 'status' => 'PENDING'],
            true
        );

        // 2. Linked via repairRequest.requestedShop (repair_job_id = null)
        [, , $viaRequestedShop] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $proTechReqShop,
            null,
            ['requested_shop_id' => $proTechReqShop->id, 'status' => 'ASSIGNED', 'title' => 'Laptop Hinge Repair'],
            ['tracking_code' => 'MRM-PROTECH-RQ', 'status' => 'PENDING'],
            false
        );

        // 3. Unrelated workshop should be filtered out
        [, , $unrelated] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $otherShop,
            null,
            ['requested_shop_id' => $otherShop->id, 'status' => 'ASSIGNED', 'title' => 'Tablet Battery Swap'],
            ['tracking_code' => 'MRM-OTHER-SHOP', 'status' => 'PENDING'],
            true
        );

        foreach (['/delivery/jobs-queue?q=ProTech', '/delivery/jobs-queue?search=ProTech'] as $searchUrl) {
            $resp = $this->actingAs($riderUser)->get($searchUrl);
            $resp->assertStatus(200);
            $resp->assertSee($viaRepairJob->tracking_code);
            $resp->assertSee($viaRequestedShop->tracking_code);
            $resp->assertDontSee($unrelated->tracking_code);
        }
    }

    /** @test */
    public function bug_3_support_and_rider_chat_show_all_11_active_jobs_without_10_item_cap(): void
    {
        $customer = $this->createUser('customer', 'Multi-Order Customer');
        [, , $shop] = $this->createVendorWithShop('Dhaka Service Lab');
        [$riderUser, $agent] = $this->createApprovedCourier('Busy Rider 11');

        $trackingCodes = [];
        for ($i = 1; $i <= 11; $i++) {
            $code = sprintf('MRM-ACT11-%02d', $i);
            $trackingCodes[] = $code;
            $this->createRepairOrderWithDeliveryJob(
                $customer,
                $shop,
                $agent,
                ['status' => 'PICKED_UP'],
                ['tracking_code' => $code, 'status' => 'IN_TRANSIT']
            );
        }

        $supportResp = $this->actingAs($riderUser)->get('/support');
        $supportResp->assertStatus(200);
        foreach ($trackingCodes as $code) {
            $supportResp->assertSee($code);
        }

        $chatResp = $this->actingAs($riderUser)->get("/support/rider-chat/{$agent->id}");
        $chatResp->assertStatus(200);
        $eligibleJobs = $chatResp->viewData('eligibleJobs');
        $this->assertCount(11, $eligibleJobs);
        foreach ($trackingCodes as $code) {
            $chatResp->assertSee($code);
        }
    }

    /** @test */
    public function bug_4_and_23_delivery_map_uses_deterministic_same_address_coords_approximate_flag_and_opaque_labels(): void
    {
        $customer = $this->createUser('customer', 'Map Customer', [
            'address' => 'Different Home Address, Dhanmondi, Dhaka',
            'latitude' => 23.7465,
            'longitude' => 90.3760,
        ]);

        // Shop without explicit coordinates -> deterministic fallback by Banani hub
        [, , $shopNoCoords] = $this->createVendorWithShop('Banani Fallback Shop', [
            'address' => 'Road 11, Banani, Dhaka',
            'latitude' => null,
            'longitude' => null,
        ]);

        // Shop with exact coordinates -> is_approximate = false
        [, , $shopWithCoords] = $this->createVendorWithShop('Exact Coord Shop', [
            'address' => 'House 7, Road 27, Dhanmondi, Dhaka',
            'latitude' => 23.7491,
            'longitude' => 90.3722,
        ]);

        [$riderUser, $agent] = $this->createApprovedCourier('Map Rider');

        $samePickup = 'House 22, Road 8, Banani, Dhaka';
        $sameDropoff = 'Sector 7, Uttara, Dhaka';

        [, , $jobOne] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shopNoCoords,
            $agent,
            ['pickup_address' => $samePickup, 'dropoff_address' => $sameDropoff],
            ['pickup_address' => $samePickup, 'dropoff_address' => $sameDropoff, 'status' => 'SCHEDULED']
        );

        [, , $jobTwo] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shopNoCoords,
            $agent,
            ['pickup_address' => $samePickup, 'dropoff_address' => $sameDropoff],
            ['pickup_address' => $samePickup, 'dropoff_address' => $sameDropoff, 'status' => 'IN_TRANSIT']
        );

        [, , $exactShopJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shopWithCoords,
            $agent,
            ['pickup_address' => $samePickup, 'dropoff_address' => $shopWithCoords->address],
            ['pickup_address' => $samePickup, 'dropoff_address' => $shopWithCoords->address, 'status' => 'DISPATCHED']
        );

        $mapResp = $this->actingAs($riderUser)->get('/delivery/map');
        $mapResp->assertStatus(200);

        $points = collect($mapResp->viewData('mapPoints'));
        $p1Pickup = $points->firstWhere('key', "{$jobOne->id}-pickup");
        $p2Pickup = $points->firstWhere('key', "{$jobTwo->id}-pickup");
        $p1Drop = $points->firstWhere('key', "{$jobOne->id}-drop");
        $p2Drop = $points->firstWhere('key', "{$jobTwo->id}-drop");
        $exactDrop = $points->firstWhere('key', "{$exactShopJob->id}-drop");

        $this->assertNotNull($p1Pickup);
        $this->assertNotNull($p2Pickup);
        $this->assertSame($p1Pickup['lat'], $p2Pickup['lat']);
        $this->assertSame($p1Pickup['lng'], $p2Pickup['lng']);
        $this->assertTrue($p1Pickup['is_approximate']);
        $this->assertTrue($p2Pickup['is_approximate']);

        $this->assertSame($p1Drop['lat'], $p2Drop['lat']);
        $this->assertSame($p1Drop['lng'], $p2Drop['lng']);
        $this->assertTrue($p1Drop['is_approximate']);

        $this->assertEquals(23.7491, $exactDrop['lat']);
        $this->assertEquals(90.3722, $exactDrop['lng']);
        $this->assertFalse($exactDrop['is_approximate']);

        // Bug #23: Solid opaque classes on map overlay label and legend (no translucent bg-[var(--card)]/95)
        $mapResp->assertSee('bg-[#ffffff]', false);
        $mapResp->assertSee('dark:bg-[#0f1713]', false);
        $mapResp->assertDontSee('bg-[var(--card)]/95', false);
        $mapResp->assertSee('Approximate location');
        // Gate 2 regression: map direction filter resets selectedPoint/selectedGroup & riderInitial is escaped
        $mapResp->assertSee('selectedPoint = null; selectedGroup = []; renderMarkers()', false);
        $mapResp->assertSee('this.escapeHtml(this.riderInitial)', false);
    }

    /** @test */
    public function bug_5_and_6_admin_deleting_rider_releases_active_jobs_soft_deletes_and_preserves_financial_history(): void
    {
        $admin = $this->createUser('admin', 'Ops Admin');
        $customer = $this->createUser('customer', 'COD Customer');
        [, , $shop] = $this->createVendorWithShop('Mirpur Electronics');
        [$riderUser, $agent] = $this->createApprovedCourier('History Rider');

        // Active pre-custody job
        [$activeReq, $activeRepairJob, $activeJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'PICKUP_SCHEDULED'],
            ['status' => 'SCHEDULED', 'tracking_code' => 'MRM-REL-POOL']
        );

        // Completed COD job with unremitted COD cash + RiderEarnings + VendorPayout
        [, , $codCompletedJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'COMPLETED'],
            [
                'direction' => 'TO_CUSTOMER',
                'status' => 'DELIVERED',
                'tracking_code' => 'MRM-COD-HIST',
                'is_cod' => true,
                'cod_amount' => 3200.00,
                'cod_collected_at' => now()->subDay(),
                'cod_remitted_at' => null,
                'delivered_at' => now()->subDay(),
            ]
        );

        $earning = RiderEarnings::create([
            'delivery_agent_id' => $agent->id,
            'delivery_job_id' => $codCompletedJob->id,
            'trip_fee' => 120.00,
            'bonus_amount' => 0.00,
            'total_earned' => 120.00,
            'payout_status' => 'requested',
            'payout_reference' => 'RDR-PYT-HIST-1',
        ]);

        $payout = VendorPayout::create([
            'shop_id' => null,
            'delivery_agent_id' => $agent->id,
            'amount' => 120.00,
            'gross_reference_amount' => 120.00,
            'commission_deducted' => 0.00,
            'currency' => 'BDT',
            'payout_method' => 'BKASH',
            'payout_account' => '01711112222',
            'status' => 'PENDING',
            'reference_code' => 'RDR-PYT-HIST-1',
        ]);

        $this->actingAs($admin)
            ->delete("/admin/delivery-agents/{$agent->id}")
            ->assertRedirect();

        // Active job returned to open pool
        $activeJob->refresh();
        $this->assertNull($activeJob->delivery_agent_id);
        $this->assertNull($activeJob->rider_name);
        $this->assertNull($activeJob->rider_phone);
        $this->assertSame('PENDING', $activeJob->status);
        $this->assertSame('ASSIGNED', $activeReq->fresh()->status);
        $this->assertSame('ASSIGNED', $activeRepairJob->fresh()->status);

        // Rider soft-deleted & deactivated
        $this->assertSoftDeleted('delivery_agents', ['id' => $agent->id]);
        $trashedAgent = DeliveryAgent::withTrashed()->findOrFail($agent->id);
        $this->assertFalse((bool) $trashedAgent->is_active);
        $this->assertSame('SUSPENDED', $trashedAgent->status);
        $this->assertFalse((bool) $riderUser->fresh()->is_active);

        // 100% of RiderEarnings, COD DeliveryJob, and VendorPayout preserved & resolvable via withTrashed()
        $this->assertDatabaseHas('rider_earnings', ['id' => $earning->id, 'delivery_agent_id' => $agent->id]);
        $this->assertDatabaseHas('delivery_jobs', ['id' => $codCompletedJob->id, 'delivery_agent_id' => $agent->id, 'cod_amount' => 3200.00]);
        $this->assertDatabaseHas('vendor_payouts', ['id' => $payout->id, 'delivery_agent_id' => $agent->id]);

        $this->assertSame($agent->id, $earning->fresh()->deliveryAgent->id);
        $this->assertSame($agent->id, $codCompletedJob->fresh()->deliveryAgent->id);
        $this->assertSame($agent->id, $payout->fresh()->deliveryAgent->id);

        // Clean rider with zero history still hard-deletes cleanly
        $cleanUser = $this->createUser('delivery_agent', 'Zero History Applicant', ['is_active' => false, 'status' => 'suspended']);
        $cleanAgent = DeliveryAgent::create([
            'user_id' => $cleanUser->id,
            'applicant_name' => 'Zero History Applicant',
            'personal_email' => 'zero.hist@gmail.com',
            'nid_number' => '1997111222334',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
            'registration_status' => 'PENDING',
            'status' => 'OFFLINE',
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->delete("/admin/delivery-agents/{$cleanAgent->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('delivery_agents', ['id' => $cleanAgent->id]);

        // Gate 2 regression: rider with ONLY active/reassigned custody job + LocationLog + RiderChatMessage (zero RiderEarnings/VendorPayout) still soft-deletes & preserves telemetry/chat
        [$custodyUser, $custodyAgent] = $this->createApprovedCourier('Telemetry Chat Rider');
        [, , $custodyJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $custodyAgent,
            ['status' => 'PICKED_UP'],
            ['status' => 'IN_TRANSIT', 'tracking_code' => 'MRM-CUST-TELEM']
        );
        $locLog = LocationLog::create([
            'delivery_agent_id' => $custodyAgent->id,
            'delivery_job_id' => $custodyJob->id,
            'latitude' => 23.7808,
            'longitude' => 90.4042,
            'recorded_at' => now(),
        ]);
        $chatMsg = RiderChatMessage::create([
            'delivery_job_id' => $custodyJob->id,
            'sender_user_id' => $custodyUser->id,
            'sender_role' => 'DELIVERY',
            'recipient_user_id' => $admin->id,
            'message' => 'Telemetry custody ping',
        ]);

        $this->actingAs($admin)
            ->delete("/admin/delivery-agents/{$custodyAgent->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('delivery_agents', ['id' => $custodyAgent->id]);
        $this->assertNull($custodyJob->fresh()->delivery_agent_id);
        $this->assertSame('PENDING', $custodyJob->fresh()->status);
        $this->assertDatabaseHas('location_logs', ['id' => $locLog->id, 'delivery_agent_id' => $custodyAgent->id]);
        $this->assertDatabaseHas('rider_chat_messages', ['id' => $chatMsg->id, 'sender_user_id' => $custodyUser->id]);
    }

    /** @test */
    public function bug_7_and_16_admin_block_and_reject_handle_pre_and_in_custody_jobs_and_log_audit_trail(): void
    {
        $admin = $this->createUser('admin', 'Governance Admin');
        $customer = $this->createUser('customer', 'Custody Customer');
        [, , $shop] = $this->createVendorWithShop('Uttara Tech Fix');

        // Scenario A: Block rider with pre-custody + in-custody active jobs
        [$riderAUser, $agentA] = $this->createApprovedCourier('Blocked Rider');
        [, , $preCustodyA] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agentA,
            ['status' => 'PICKUP_SCHEDULED'],
            ['status' => 'DISPATCHED', 'tracking_code' => 'MRM-BLK-PRE']
        );
        [, , $inCustodyA] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agentA,
            ['status' => 'PICKED_UP'],
            ['status' => 'IN_TRANSIT', 'tracking_code' => 'MRM-BLK-CUST']
        );

        $blockResp = $this->actingAs($admin)->post("/admin/delivery-agents/{$agentA->id}/block");
        $blockResp->assertRedirect();
        $blockWarning = (string) session('warning');
        $this->assertStringContainsString('MRM-BLK-PRE', $blockWarning);
        $this->assertStringContainsString('MRM-BLK-CUST', $blockWarning);
        $this->assertStringContainsString('URGENT', $blockWarning);

        $this->assertNull($preCustodyA->fresh()->delivery_agent_id);
        $this->assertSame('PENDING', $preCustodyA->fresh()->status);
        $this->assertSame($agentA->id, $inCustodyA->fresh()->delivery_agent_id);
        $this->assertSame('IN_TRANSIT', $inCustodyA->fresh()->status);
        $this->assertFalse((bool) $agentA->fresh()->is_active);
        $this->assertFalse((bool) $riderAUser->fresh()->is_active);

        // Bug #16: AuditLog created with action = 'delivery_agent_suspended'
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'delivery_agent_suspended',
            'target_resource' => "delivery_agents:{$agentA->id}",
        ]);
        $suspendLog = AuditLog::where('action', 'delivery_agent_suspended')
            ->where('target_resource', "delivery_agents:{$agentA->id}")
            ->firstOrFail();
        $this->assertContains('MRM-BLK-PRE', $suspendLog->payload_after['returned_codes']);
        $this->assertContains('MRM-BLK-CUST', $suspendLog->payload_after['in_custody_codes']);

        // Scenario B: Reject rider with pre-custody + in-custody active jobs
        [, $agentB] = $this->createApprovedCourier('Rejected Rider');
        [, , $preCustodyB] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agentB,
            ['status' => 'PICKUP_SCHEDULED'],
            ['status' => 'SCHEDULED', 'tracking_code' => 'MRM-REJ-PRE']
        );
        [, , $inCustodyB] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agentB,
            ['status' => 'PICKED_UP'],
            ['status' => 'PICKED_UP', 'tracking_code' => 'MRM-REJ-CUST']
        );

        $rejectResp = $this->actingAs($admin)->post("/admin/delivery-agents/{$agentB->id}/reject", [
            'rejection_reason' => 'Driving license expired.',
        ]);
        $rejectResp->assertRedirect();
        $rejectWarning = (string) session('warning');
        $this->assertStringContainsString('MRM-REJ-PRE', $rejectWarning);
        $this->assertStringContainsString('MRM-REJ-CUST', $rejectWarning);

        $this->assertNull($preCustodyB->fresh()->delivery_agent_id);
        $this->assertSame('PENDING', $preCustodyB->fresh()->status);
        $this->assertSame($agentB->id, $inCustodyB->fresh()->delivery_agent_id);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'delivery_agent_rejected',
            'target_resource' => "delivery_agents:{$agentB->id}",
        ]);
    }

    /** @test */
    public function bug_8_cancelled_or_rejected_parent_order_blocks_claim_and_advance_and_hides_accept_button(): void
    {
        $customer = $this->createUser('customer', 'Cancelled Customer');
        [, , $shop] = $this->createVendorWithShop('Cancel Check Shop');
        [$riderUser, $agent] = $this->createApprovedCourier('Direct Link Rider');

        // Case 1: Parent RepairRequest is CANCELLED while DeliveryJob is still PENDING
        [, , $cancelledReqDelivery] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            null,
            ['status' => 'CANCELLED'],
            ['status' => 'PENDING', 'tracking_code' => 'MRM-CANC-REQ']
        );

        $orderPage = $this->actingAs($riderUser)->get("/delivery/order/{$cancelledReqDelivery->id}");
        $orderPage->assertStatus(200);
        $orderPage->assertSee('Order Cancelled / Closed');
        $orderPage->assertDontSee('Accept Job');

        $this->actingAs($riderUser)
            ->postJson("/delivery/jobs/{$cancelledReqDelivery->id}/claim")
            ->assertStatus(422);

        $this->assertSame('CANCELLED', $cancelledReqDelivery->fresh()->status);
        $this->assertNull($cancelledReqDelivery->fresh()->delivery_agent_id);

        // Case 2: Assigned DeliveryJob whose parent RepairJob is REJECTED cannot advance milestone
        [, , $rejectedJobDelivery] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'REJECTED'],
            ['status' => 'SCHEDULED', 'tracking_code' => 'MRM-REJ-JOB']
        );
        $rejectedJobDelivery->repairJob->update(['status' => 'REJECTED']);

        $this->actingAs($riderUser)
            ->postJson("/delivery/jobs/{$rejectedJobDelivery->id}/milestone", ['milestone' => 'DISPATCHED'])
            ->assertStatus(422);

        $this->assertSame('CANCELLED', $rejectedJobDelivery->fresh()->status);
    }

    /** @test */
    public function bug_9_nid_uniqueness_enforced_across_active_soft_deleted_edits_and_postgres_unique_index(): void
    {
        $sharedNid = '1995123456789';
        [, $existingAgent] = $this->createApprovedCourier('First NID Rider', $sharedNid);

        // 1. New applicant with same NID as active rider is rejected
        $this->post('/delivery-agent/register', [
            'name' => 'Duplicate Applicant',
            'phone' => '+8801711223344',
            'personal_email' => 'dup.nid1@gmail.com',
            'nid_number' => $sharedNid,
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-101010-M',
        ])->assertSessionHasErrors('nid_number');

        // 2. Soft-delete first rider -> NID remains blocked on registration
        $existingAgent->delete();
        $this->post('/delivery-agent/register', [
            'name' => 'Duplicate Trashed Applicant',
            'phone' => '+8801711223355',
            'personal_email' => 'dup.nid2@gmail.com',
            'nid_number' => $sharedNid,
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-202020-M',
        ])->assertSessionHasErrors('nid_number');

        // 3. Edit flow also rejects switching NID to another rider's NID
        $secondNid = '1998987654321';
        $this->post('/delivery-agent/register', [
            'name' => 'Second Applicant',
            'phone' => '+8801711223366',
            'personal_email' => 'second.nid@gmail.com',
            'nid_number' => $secondNid,
            'vehicle_type' => 'scooter',
            'license_number' => 'DK-303030-S',
        ])->assertRedirect('/delivery/login');

        $secondAgent = DeliveryAgent::where('personal_email', 'second.nid@gmail.com')->firstOrFail();
        $this->post('/delivery-agent/status/send-otp', ['personal_email' => 'second.nid@gmail.com']);
        $this->post('/delivery-agent/status/verify-otp', [
            'personal_email' => 'second.nid@gmail.com',
            'otp' => $secondAgent->fresh()->status_otp_code,
        ]);

        $this->post('/delivery-agent/edit', [
            'name' => 'Second Applicant',
            'phone' => '+8801711223366',
            'nid_number' => $sharedNid,
            'vehicle_type' => 'scooter',
            'license_number' => 'DK-303030-S',
        ])->assertSessionHasErrors('nid_number');

        // 4. PostgreSQL unique index enforces uniqueness at DB level even bypassing Eloquent
        $thirdUser = $this->createUser('delivery_agent', 'Raw DB User');
        $this->expectException(QueryException::class);
        DB::table('delivery_agents')->insert([
            'user_id' => $thirdUser->id,
            'nid_number' => $sharedNid,
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-999999-M',
            'registration_status' => 'PENDING',
            'status' => 'OFFLINE',
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @test */
    public function bug_10_rider_active_job_cap_of_5_blocks_sixth_claim_and_disables_accept_buttons(): void
    {
        $this->assertSame(5, DeliveryLifecycleService::MAX_ACTIVE_JOBS_PER_RIDER);

        $customer = $this->createUser('customer', 'Cap Customer');
        [, , $shop] = $this->createVendorWithShop('Cap Check Workshop');
        [$riderUser, $agent] = $this->createApprovedCourier('Capped Rider');

        for ($i = 1; $i <= 5; $i++) {
            $this->createRepairOrderWithDeliveryJob(
                $customer,
                $shop,
                $agent,
                ['status' => 'PICKUP_SCHEDULED'],
                ['status' => 'SCHEDULED', 'tracking_code' => "MRM-CAP-0{$i}"]
            );
        }

        [, , $sixthJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            null,
            ['status' => 'ASSIGNED'],
            ['status' => 'PENDING', 'tracking_code' => 'MRM-CAP-06']
        );

        // 6th job claim rejected with 422 JSON and web validation error
        $this->actingAs($riderUser)
            ->postJson("/delivery/jobs/{$sixthJob->id}/claim")
            ->assertStatus(422);

        $this->actingAs($riderUser)
            ->post("/delivery/jobs/{$sixthJob->id}/claim")
            ->assertSessionHasErrors('job');

        $this->assertNull($sixthJob->fresh()->delivery_agent_id);

        // Job Queue shows 5 / 5 cap & disabled Accept button
        $queueResp = $this->actingAs($riderUser)->get('/delivery/jobs-queue');
        $queueResp->assertStatus(200);
        $queueResp->assertSee('Active: 5 / 5');
        $queueResp->assertSee('Accept Job (Max 5 Active)');

        // Order Details shows 5/5 cap & disabled Accept button
        $orderResp = $this->actingAs($riderUser)->get("/delivery/order/{$sixthJob->id}");
        $orderResp->assertStatus(200);
        $orderResp->assertSee('Accept Job (Active Limit 5/5)');
    }

    /** @test */
    public function bug_11_delayed_warning_renders_past_sla_on_order_details_job_queue_and_dashboard(): void
    {
        $customer = $this->createUser('customer', 'SLA Customer');
        [, , $shop] = $this->createVendorWithShop('SLA Monitor Lab');
        [$riderUser, $agent] = $this->createApprovedCourier('SLA Rider');

        $elevenDaysAgo = now()->subDays(11);
        [, , $delayedJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'PICKED_UP'],
            [
                'type' => 'REGULAR',
                'status' => 'IN_TRANSIT',
                'tracking_code' => 'MRM-DELAY-11D',
                'picked_up_at' => $elevenDaysAgo,
                'milestone_timestamps' => ['IN_TRANSIT' => $elevenDaysAgo->toIso8601String()],
            ]
        );

        // Express job past 24h (26h) is also delayed
        $twentySixHoursAgo = now()->subHours(26);
        [, , $expressDelayed] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'PICKED_UP'],
            [
                'type' => 'EXPRESS',
                'status' => 'DISPATCHED',
                'tracking_code' => 'MRM-EXP-26H',
                'dispatched_at' => $twentySixHoursAgo,
                'milestone_timestamps' => ['DISPATCHED' => $twentySixHoursAgo->toIso8601String()],
            ]
        );

        // Fresh job within SLA returns null delayInfo
        $twoHoursAgo = now()->subHours(2);
        [, , $freshJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'PICKUP_SCHEDULED'],
            [
                'type' => 'REGULAR',
                'status' => 'SCHEDULED',
                'tracking_code' => 'MRM-FRESH-2H',
                'scheduled_at' => $twoHoursAgo,
                'milestone_timestamps' => ['SCHEDULED' => $twoHoursAgo->toIso8601String()],
            ]
        );

        $this->assertNotNull(DeliveryLifecycleService::delayInfo($delayedJob));
        $this->assertNotNull(DeliveryLifecycleService::delayInfo($expressDelayed));
        $this->assertNull(DeliveryLifecycleService::delayInfo($freshJob));

        $orderResp = $this->actingAs($riderUser)->get("/delivery/order/{$delayedJob->id}");
        $orderResp->assertStatus(200);
        $orderResp->assertSee('Delayed');
        $orderResp->assertSee('11 days in current stage');

        $queueResp = $this->actingAs($riderUser)->get('/delivery/jobs-queue?tab=active');
        $queueResp->assertStatus(200);
        $queueResp->assertSee('Delayed');
        $queueResp->assertSee('11 days in current stage');

        $dashResp = $this->actingAs($riderUser)->get('/delivery');
        $dashResp->assertStatus(200);
        $dashResp->assertSee('Delayed');
    }

    /** @test */
    public function bug_12_13_and_22_canonical_4_steps_contact_support_chat_link_and_otp_input_classes(): void
    {
        $customer = $this->createUser('customer', 'Stage Customer');
        [, , $shop] = $this->createVendorWithShop('Stage Sync Shop');
        [$riderUser, $agent] = $this->createApprovedCourier('Stage Rider');

        [, , $job] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'PICKUP_SCHEDULED'],
            [
                'direction' => 'TO_SHOP',
                'status' => 'DISPATCHED',
                'tracking_code' => 'MRM-STAGE-4',
                'pickup_otp' => '4321',
            ]
        );

        $canonical = DeliveryLifecycleService::canonicalStages($job);
        $this->assertCount(4, $canonical);
        $this->assertSame(['Pickup Scheduled', 'Picked Up', 'En Route to Shop', 'At Shop'], array_column($canonical, 'label'));

        $queueResp = $this->actingAs($riderUser)->get('/delivery/jobs-queue?tab=active');
        $queueResp->assertStatus(200);
        foreach ($canonical as $stage) {
            $queueResp->assertSee($stage['label']);
        }
        // Bug #22: widened OTP input & non-clipped placeholder
        $queueResp->assertSee('sm:w-44', false);
        $queueResp->assertSee('placeholder:tracking-normal', false);
        $queueResp->assertSee('placeholder="4-digit OTP"', false);

        $orderResp = $this->actingAs($riderUser)->get("/delivery/order/{$job->id}");
        $orderResp->assertStatus(200);
        foreach ($canonical as $stage) {
            $orderResp->assertSee($stage['label']);
        }
        $orderResp->assertDontSee('Pending Acceptance');
        $orderResp->assertSee('sm:w-44', false);
        $orderResp->assertSee('placeholder:tracking-normal', false);

        // Bug #13: Contact Support points directly to rider chat with recipient_role=ADMIN, NOT /support?order_id=
        $expectedChatUrl = route('support.rider-chat.show', [
            'riderId' => $agent->id,
            'recipient_role' => 'ADMIN',
            'delivery_job_id' => $job->id,
        ]);
        $orderResp->assertSee($expectedChatUrl);
        $orderResp->assertSee('Contact Support');
        $orderResp->assertDontSee('/support?order_id=', false);
    }

    /** @test */
    public function bug_14_and_15_friendly_419_token_mismatch_and_unauthenticated_login_warning_and_401_simulate(): void
    {
        Route::post('/delivery/_test-csrf-419', function () {
            throw new TokenMismatchException('CSRF token mismatch.');
        });

        // Bug #14: JSON 419 returns friendly refresh payload without raw "CSRF token mismatch."
        $json419 = $this->postJson('/delivery/_test-csrf-419');
        $json419->assertStatus(419)
            ->assertJson([
                'ok' => false,
                'requires_refresh' => true,
            ]);
        $this->assertStringNotContainsString('CSRF token mismatch', (string) $json419->getContent());

        // Bug #14: Web 419 redirects safely with friendly warning flash
        $web419 = $this->from('/delivery/map')->post('/delivery/_test-csrf-419');
        $web419->assertRedirect('/delivery/map');
        $web419->assertSessionHas('warning', 'Your session refreshed after a site update. Please try again.');

        // Gate 2 regression: Handler blocks unsafe Referer values on 419 (/\\evil.com, http:evil.com, https:evil.com, userinfo)
        foreach (['/\\evil.com', 'http:evil.com', 'https:evil.com', 'https://user:pass@localhost/delivery/map'] as $maliciousReferer) {
            $unsafe419 = $this->post('/delivery/_test-csrf-419', [], ['Referer' => $maliciousReferer]);
            $unsafe419->assertRedirect('/delivery/login');
            $unsafe419->assertSessionHas('warning', 'Your session refreshed after a site update. Please try again.');
        }

        // Bug #15: Unauthenticated /delivery/* routes carry 'Please sign in again.' flash and login page renders it
        $customer = $this->createUser('customer', 'Guest Redirect Customer');
        [, , $shop] = $this->createVendorWithShop('Auth Redirect Shop');
        [, , $job] = $this->createRepairOrderWithDeliveryJob($customer, $shop, null);

        foreach (['/delivery/map', "/delivery/order/{$job->id}", '/delivery/earnings'] as $protectedUrl) {
            $resp = $this->get($protectedUrl);
            $resp->assertRedirect('/delivery/login');
            $resp->assertSessionHas('warning', 'Please sign in again.');
        }

        $loginWithFlash = $this->withSession(['warning' => 'Please sign in again.'])->get('/delivery/login');
        $loginWithFlash->assertStatus(200);
        $loginWithFlash->assertSee('Please sign in again.');

        // Bug #14: Unauthenticated JSON simulate returns 401
        $this->postJson('/delivery/location/simulate')
            ->assertStatus(401)
            ->assertJson([
                'ok' => false,
                'message' => 'Please sign in again.',
            ]);

        // Gate 2 regression: SUSPENDED rider (even with is_active=true) is blocked on /delivery/map and /delivery/location/simulate
        [$suspendedUser, $suspendedAgent] = $this->createApprovedCourier('Suspended Map Rider');
        $suspendedAgent->update(['status' => 'SUSPENDED']);
        $this->actingAs($suspendedUser)
            ->get('/delivery/map')
            ->assertRedirect('/delivery/login')
            ->assertSessionHas('warning', 'Please sign in again.');
        $this->actingAs($suspendedUser)
            ->postJson('/delivery/location/simulate')
            ->assertStatus(403);
    }

    /** @test */
    public function bug_17_profile_masks_nid_while_admin_verification_shows_full_nid(): void
    {
        $admin = $this->createUser('admin', 'NID Admin');
        $fullNid = '1996269481011';
        [$riderUser] = $this->createApprovedCourier('Masked Rider', $fullNid);

        $profileResp = $this->actingAs($riderUser)->get('/delivery/profile');
        $profileResp->assertStatus(200);
        $profileResp->assertSee('19*******1011');
        $profileResp->assertDontSee($fullNid);

        $adminResp = $this->actingAs($admin)->get('/admin/delivery-agents/pending');
        $adminResp->assertStatus(200);
        $adminResp->assertSee($fullNid);
    }

    /** @test */
    public function bug_18_19_and_20_earnings_disables_withdraw_below_500_sorts_newest_first_and_paginates_12_per_page(): void
    {
        $customer = $this->createUser('customer', 'Earnings Customer');
        [, , $shop] = $this->createVendorWithShop('Earnings Lab');

        // Part A: Balance < 500 -> Withdraw button has HTML disabled attribute
        [$lowRiderUser, $lowAgent] = $this->createApprovedCourier('Low Balance Rider');
        [, , $lowJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $lowAgent,
            ['status' => 'COMPLETED'],
            ['status' => 'DELIVERED', 'fee' => 350.00, 'delivered_at' => now()->subHours(2)]
        );
        RiderEarnings::create([
            'delivery_agent_id' => $lowAgent->id,
            'delivery_job_id' => $lowJob->id,
            'trip_fee' => 350.00,
            'bonus_amount' => 0.00,
            'total_earned' => 350.00,
            'payout_status' => 'unpaid',
        ]);

        $lowEarningsResp = $this->actingAs($lowRiderUser)->get('/delivery/earnings');
        $lowEarningsResp->assertStatus(200);
        $lowEarningsResp->assertSee('disabled aria-disabled="true"', false);
        $lowEarningsResp->assertSee('Withdraw BDT 350');

        // Part B: 15 trips with out-of-order ID vs delivered_at -> newest-first sort & 12 per page pagination
        [$richRiderUser, $richAgent] = $this->createApprovedCourier('Rich Balance Rider');

        // Create older trip FIRST (smaller ID)
        [, , $olderJobSmallerId] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $richAgent,
            ['status' => 'COMPLETED'],
            ['status' => 'DELIVERED', 'fee' => 100.00, 'delivered_at' => now()->subDays(10)]
        );
        RiderEarnings::create([
            'delivery_agent_id' => $richAgent->id,
            'delivery_job_id' => $olderJobSmallerId->id,
            'trip_fee' => 100.00,
            'bonus_amount' => 0.00,
            'total_earned' => 100.00,
            'payout_status' => 'unpaid',
        ]);

        // Create 13 middle trips
        for ($i = 1; $i <= 13; $i++) {
            [, , $midJob] = $this->createRepairOrderWithDeliveryJob(
                $customer,
                $shop,
                $richAgent,
                ['status' => 'COMPLETED'],
                ['status' => 'DELIVERED', 'fee' => 100.00, 'delivered_at' => now()->subDays(5)->addMinutes($i)]
            );
            RiderEarnings::create([
                'delivery_agent_id' => $richAgent->id,
                'delivery_job_id' => $midJob->id,
                'trip_fee' => 100.00,
                'bonus_amount' => 0.00,
                'total_earned' => 100.00,
                'payout_status' => 'unpaid',
            ]);
        }

        // Create newest trip with smaller delivered_at delta (most recent delivered_at), and verify ordering against an older-dated larger-ID trip
        [, , $olderJobLargerId] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $richAgent,
            ['status' => 'COMPLETED'],
            ['status' => 'DELIVERED', 'fee' => 100.00, 'delivered_at' => now()->subDays(12)]
        );
        RiderEarnings::create([
            'delivery_agent_id' => $richAgent->id,
            'delivery_job_id' => $olderJobLargerId->id,
            'trip_fee' => 100.00,
            'bonus_amount' => 0.00,
            'total_earned' => 100.00,
            'payout_status' => 'unpaid',
        ]);

        // Update first job to be the newest delivered_at so smaller ID must rank BEFORE larger ID
        $olderJobSmallerId->update(['delivered_at' => now()->subMinutes(5)]);

        // Create a pending COD job too so COD Cash Held section renders alongside paginated ledger
        $olderJobSmallerId->update([
            'is_cod' => true,
            'cod_amount' => 1250.00,
            'cod_collected_at' => now()->subMinutes(5),
            'cod_remitted_at' => null,
        ]);

        $page1 = $this->actingAs($richRiderUser)->get('/delivery/earnings');
        $page1->assertStatus(200);
        $page1->assertDontSee('disabled aria-disabled="true"', false);
        $page1->assertSee('BDT 1,500.00');
        $page1->assertSee('15 completed courier trips');
        $this->assertSame(12, $page1->viewData('earnings')->count());
        $this->assertSame(15, $page1->viewData('earnings')->total());
        // Gate 2 regression: single pagination block (no duplicate $earnings->links() inside COD Cash Held)
        $this->assertSame(1, substr_count((string) $page1->getContent(), 'aria-label="Pagination Navigation"'));
        // Newest trip (smaller ID with newest delivered_at) is on page 1; oldest trip (larger ID) is pushed to page 2
        $page1->assertSee("Delivery Trip #{$olderJobSmallerId->id}");
        $page1->assertDontSee("Delivery Trip #{$olderJobLargerId->id}");

        $page2 = $this->actingAs($richRiderUser)->get('/delivery/earnings?page=2');
        $page2->assertStatus(200);
        $this->assertSame(3, $page2->viewData('earnings')->count());
        $page2->assertSee("Delivery Trip #{$olderJobLargerId->id}");
        // KPI totals remain full across pagination
        $page2->assertSee('BDT 1,500.00');
        $page2->assertSee('15 completed courier trips');
    }

    /** @test */
    public function bug_24_gps_simulate_with_zero_active_jobs_returns_clean_422_and_warning_with_no_null_location_log(): void
    {
        [$riderUser] = $this->createApprovedCourier('Idle Simulate Rider');

        $jsonResp = $this->actingAs($riderUser)->postJson('/delivery/location/simulate');
        $jsonResp->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'message' => 'No active delivery job found. Accept a job before simulating GPS route.',
            ]);

        $webResp = $this->actingAs($riderUser)
            ->from('/delivery/map')
            ->post('/delivery/location/simulate');
        $webResp->assertRedirect('/delivery/map');
        $webResp->assertSessionHas('warning', 'No active delivery job found. Accept a job before simulating GPS route.');

        $this->assertSame(0, LocationLog::count());
    }

    /** @test */
    public function bug_25_and_26_bd_time_with_date_renders_across_chat_order_details_and_earnings_while_db_stays_utc(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('Asia/Dhaka', config('app.display_timezone'));

        $admin = $this->createUser('admin', 'BD Time Admin');
        $customer = $this->createUser('customer', 'BD Time Customer');
        [, , $shop] = $this->createVendorWithShop('BD Time Shop');
        [$riderUser, $agent] = $this->createApprovedCourier('BD Time Rider');

        $utcMoment = Carbon::create(2026, 12, 25, 11, 56, 0, 'UTC');

        [, , $job] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'COMPLETED'],
            [
                'status' => 'DELIVERED',
                'delivered_at' => $utcMoment,
                'milestone_timestamps' => ['DELIVERED' => $utcMoment->toIso8601String()],
            ]
        );

        RiderEarnings::create([
            'delivery_agent_id' => $agent->id,
            'delivery_job_id' => $job->id,
            'trip_fee' => 120.00,
            'bonus_amount' => 0.00,
            'total_earned' => 120.00,
            'payout_status' => 'unpaid',
        ]);

        $msg = new RiderChatMessage([
            'delivery_job_id' => null,
            'sender_user_id' => $riderUser->id,
            'sender_role' => 'DELIVERY',
            'recipient_user_id' => $admin->id,
            'message' => 'Arriving at Banani hub.',
        ]);
        $msg->created_at = $utcMoment;
        $msg->updated_at = $utcMoment;
        $msg->save();

        $payload = $msg->fresh(['sender', 'recipient'])->toChatPayload($agent->id);
        $this->assertSame('25 Dec 2026, 5:56 PM', $payload['formatted_time']);

        // Chat JSON & HTML show Bangladesh date + time
        $this->actingAs($riderUser)
            ->getJson("/support/rider-chat/{$agent->id}/messages")
            ->assertStatus(200)
            ->assertJsonPath('data.messages.0.formatted_time', '25 Dec 2026, 5:56 PM');

        $this->actingAs($riderUser)
            ->get("/support/rider-chat/{$agent->id}")
            ->assertStatus(200)
            ->assertSee('25 Dec 2026, 5:56 PM');

        // Order Details & Earnings show Bangladesh date + time
        $this->actingAs($riderUser)
            ->get("/delivery/order/{$job->id}")
            ->assertStatus(200)
            ->assertSee('25 Dec 2026, 5:56 PM');

        $this->actingAs($riderUser)
            ->get('/delivery/earnings')
            ->assertStatus(200)
            ->assertSee('25 Dec 2026, 5:56 PM');
    }

    /** @test */
    public function additional_checks_idempotent_job_creation_double_submit_lock_support_chat_e2e_registration_and_otp_dispatch(): void
    {
        // 1. Question for Farhan: ensureDeliveryJob is idempotent & requests/create has submitting lock
        $customer = $this->createUser('customer', 'Idempotent Customer');
        [, , $shop] = $this->createVendorWithShop('Idempotent Shop');
        $repairRequest = RepairRequest::factory()->create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'status' => 'ASSIGNED',
        ]);
        $repairJob = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'ASSIGNED',
            'final_quoted_amount' => 1800.00,
        ]);

        $lifecycle = app(DeliveryLifecycleService::class);
        $first = $lifecycle->ensureDeliveryJob($repairRequest, $repairJob, 'TO_SHOP');
        $second = $lifecycle->ensureDeliveryJob($repairRequest, $repairJob, 'TO_SHOP');
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, DeliveryJob::where('repair_request_id', $repairRequest->id)->where('direction', 'TO_SHOP')->count());

        $createPage = $this->actingAs($customer)->get('/requests/create');
        $createPage->assertStatus(200);
        $createPage->assertSee('submitting: false', false);
        $createPage->assertSee('if (submitting)', false);

        // 2. Not Tested Yet #1: Rider <-> Admin support chat E2E, bell alert, & thread isolation
        $admin = $this->createUser('admin', 'Dispatch Support Admin');
        [$riderUser, $agent] = $this->createApprovedCourier('Chat E2E Rider');

        [, , $tripJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            ['status' => 'PICKED_UP'],
            ['status' => 'IN_TRANSIT', 'tracking_code' => 'MRM-ISO-CHAT']
        );

        // Customer sends a trip-scoped message
        $this->actingAs($customer)
            ->postJson('/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $tripJob->id,
                'message' => 'Customer trip-only secret note',
            ])
            ->assertStatus(201);

        // Rider sends general support message to ADMIN (delivery_job_id = null)
        $this->actingAs($riderUser)
            ->postJson('/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'recipient_role' => 'ADMIN',
                'message' => 'Rider needs admin dispatch help',
            ])
            ->assertStatus(201);

        $this->assertTrue(
            UserNotification::where('user_id', $admin->id)
                ->where('type', 'RIDER_CHAT_MESSAGE')
                ->exists()
        );

        // Admin general support view isolates general support from trip-specific customer chat
        $adminGeneralChat = $this->actingAs($admin)->get("/support/rider-chat/{$agent->id}");
        $adminGeneralChat->assertStatus(200);
        $adminGeneralChat->assertSee('Rider needs admin dispatch help');
        $adminGeneralChat->assertDontSee('Customer trip-only secret note');
        // Gate 2 regression: rider-chat.blade.php subscribes to meramot-rider-chat-message & isolates general support for admin and delivery
        $adminGeneralChat->assertSee('meramot-rider-chat-message', false);
        $adminGeneralChat->assertSee("this.callerRole === 'delivery' || this.callerRole === 'admin'", false);

        // Admin replies -> Rider sees reply
        $this->actingAs($admin)
            ->postJson('/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'message' => 'Admin received your message, proceed to Banani.',
            ])
            ->assertStatus(201);

        $this->actingAs($riderUser)
            ->get("/support/rider-chat/{$agent->id}")
            ->assertStatus(200)
            ->assertSee('Admin received your message, proceed to Banani.');

        // 3. Not Tested Yet #2: Rider application form maxlength="20", valid submission, unmasked edit, duplicate NID
        $regForm = $this->get('/delivery-agent/register');
        $regForm->assertStatus(200);
        $regForm->assertSee('maxlength="20"', false);

        $applicantNid = '1994555666777';
        $this->post('/delivery-agent/register', [
            'name' => 'Farhan Applicant',
            'phone' => '+880 1711-223344',
            'personal_email' => 'farhan.applicant@gmail.com',
            'nid_number' => $applicantNid,
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-445566-M',
            'nid_document' => $this->fakePngUpload('nid.png'),
        ])->assertRedirect('/delivery/login');

        $newAgent = DeliveryAgent::where('personal_email', 'farhan.applicant@gmail.com')->firstOrFail();
        $this->assertSame('PENDING', $newAgent->registration_status);
        $this->assertSame('+8801711223344', $newAgent->applicant_phone);

        // 4. Not Tested Yet #3: Email OTP & notification_logs dispatch + 5-attempt lockout
        // (a) AdminDeliveryController@sendStatusOtp & verifyStatusOtp
        $this->post('/delivery-agent/status/send-otp', [
            'personal_email' => 'farhan.applicant@gmail.com',
        ])->assertRedirect('/delivery-agent/status');

        $this->assertTrue(
            DB::table('notification_logs')
                ->where('channel', 'EMAIL')
                ->where('recipient', 'farhan.applicant@gmail.com')
                ->where('status', 'SENT')
                ->exists()
        );

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/delivery-agent/status/verify-otp', [
                'personal_email' => 'farhan.applicant@gmail.com',
                'otp' => '000000',
            ])->assertSessionHasErrors('otp');
        }
        $this->assertNull($newAgent->fresh()->status_otp_code);

        // Resend valid OTP -> verify -> owner sees unmasked NID on edit page
        $this->post('/delivery-agent/status/send-otp', [
            'personal_email' => 'farhan.applicant@gmail.com',
        ])->assertRedirect('/delivery-agent/status');

        $validStatusOtp = $newAgent->fresh()->status_otp_code;
        $this->post('/delivery-agent/status/verify-otp', [
            'personal_email' => 'farhan.applicant@gmail.com',
            'otp' => $validStatusOtp,
        ])->assertRedirect('/delivery-agent/status');

        $this->get('/delivery-agent/edit')
            ->assertStatus(200)
            ->assertSee($applicantNid);

        // (b) AuthController@sendVerificationOtp & verifyOtp lockout + success
        $unverifiedUser = $this->createUser('customer', 'OTP Verify User', [
            'email' => 'otp.verify@gmail.com',
            'is_email_verified' => false,
        ]);

        $this->actingAs($unverifiedUser)
            ->post('/verify-email-otp/send', ['channel' => 'email'])
            ->assertRedirect();

        $this->assertTrue(
            DB::table('notification_logs')
                ->where('channel', 'EMAIL')
                ->where('recipient', 'otp.verify@gmail.com')
                ->where('status', 'SENT')
                ->exists()
        );

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($unverifiedUser)
                ->post('/verify-email-otp', ['channel' => 'email', 'otp' => '000000'])
                ->assertSessionHasErrors('otp');
        }
        $this->assertNull($unverifiedUser->fresh()->email_otp_code);

        $this->actingAs($unverifiedUser)
            ->post('/verify-email-otp/send', ['channel' => 'email'])
            ->assertRedirect();

        $validEmailOtp = $unverifiedUser->fresh()->email_otp_code;
        $this->actingAs($unverifiedUser)
            ->post('/verify-email-otp', ['channel' => 'email', 'otp' => $validEmailOtp])
            ->assertRedirect('/');

        $this->assertTrue((bool) $unverifiedUser->fresh()->is_email_verified);
    }
}
