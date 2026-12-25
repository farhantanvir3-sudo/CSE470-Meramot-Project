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

        // Gate 2 regression updated for Bug #27 & #30: rider holding an IN_TRANSIT job CANNOT be deleted; once reassigned, rider soft-deletes & preserves telemetry/chat
        [$custodyUser, $custodyAgent] = $this->createApprovedCourier('Telemetry Chat Rider');
        [, $recoveryAgent] = $this->createApprovedCourier('Recovery Rider');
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

        // Deleting while holding IN_TRANSIT device MUST be blocked (Bug #27)
        $this->actingAs($admin)
            ->delete("/admin/delivery-agents/{$custodyAgent->id}")
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertNotSoftDeleted('delivery_agents', ['id' => $custodyAgent->id]);
        $this->assertSame($custodyAgent->id, $custodyJob->fresh()->delivery_agent_id);
        $this->assertSame('IN_TRANSIT', $custodyJob->fresh()->status);

        // Reassign IN_TRANSIT job to recovery rider (Bug #30) preserving custody status
        $this->actingAs($admin)
            ->post("/admin/delivery-jobs/{$custodyJob->id}/reassign", [
                'target_agent_id' => $recoveryAgent->id,
                'reason' => 'Device handed over to recovery courier',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame($recoveryAgent->id, $custodyJob->fresh()->delivery_agent_id);
        $this->assertSame('IN_TRANSIT', $custodyJob->fresh()->status);

        // Now former rider can be archived cleanly without resetting the trip, preserving telemetry & chat
        $this->actingAs($admin)
            ->delete("/admin/delivery-agents/{$custodyAgent->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('delivery_agents', ['id' => $custodyAgent->id]);
        $this->assertSame($recoveryAgent->id, $custodyJob->fresh()->delivery_agent_id);
        $this->assertSame('IN_TRANSIT', $custodyJob->fresh()->status);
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
            'profile_picture' => $this->fakePngUpload('p1.png'),
            'nid_document' => $this->fakePngUpload('n1.png'),
            'license_document' => $this->fakePngUpload('l1.png'),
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
            'profile_picture' => $this->fakePngUpload('p2.png'),
            'nid_document' => $this->fakePngUpload('n2.png'),
            'license_document' => $this->fakePngUpload('l2.png'),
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
            'profile_picture' => $this->fakePngUpload('p3.png'),
            'nid_document' => $this->fakePngUpload('n3.png'),
            'license_document' => $this->fakePngUpload('l3.png'),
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
        $this->assertSame(['En Route to Customer', 'Picked Up', 'En Route to Shop', 'At Shop'], array_column($canonical, 'label'));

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

        // Before unremitted COD cash is held, withdrawal is enabled (>= 500 BDT)
        $unlockedPage = $this->actingAs($richRiderUser)->get('/delivery/earnings');
        $unlockedPage->assertStatus(200);
        $unlockedPage->assertDontSee('disabled aria-disabled="true"', false);

        // Create a pending COD job too so COD Cash Held section renders alongside paginated ledger & locks withdrawal (Bug #29)
        $olderJobSmallerId->update([
            'is_cod' => true,
            'cod_amount' => 1250.00,
            'cod_collected_at' => now()->subMinutes(5),
            'cod_remitted_at' => null,
        ]);

        $page1 = $this->actingAs($richRiderUser)->get('/delivery/earnings');
        $page1->assertStatus(200);
        $page1->assertSee('Withdrawal locked: remit');
        $page1->assertSee('aria-disabled="true"', false);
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
            'profile_picture' => $this->fakePngUpload('profile.png'),
            'nid_document' => $this->fakePngUpload('nid.png'),
            'license_document' => $this->fakePngUpload('license.png'),
        ])->assertRedirect('/delivery/login');

        $newAgent = DeliveryAgent::where('personal_email', 'farhan.applicant@gmail.com')->firstOrFail();
        $this->assertSame('PENDING', $newAgent->registration_status);
        $this->assertSame('01711223344', $newAgent->applicant_phone);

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

    /** @test */
    public function bug_3_chat_active_count_matches_real_active_trips_across_support_and_rider_chat(): void
    {
        $admin = $this->createUser('admin', 'Chat Count Admin');
        $customer = $this->createUser('customer', 'Chat Count Customer');
        [, , $shop] = $this->createVendorWithShop('Chat Count Shop');
        [$riderUser, $riderAgent] = $this->createApprovedCourier('Chat Count Rider');

        // 2 real active trips
        $this->createRepairOrderWithDeliveryJob($customer, $shop, $riderAgent, ['status' => 'PICKUP_SCHEDULED'], ['status' => 'SCHEDULED', 'tracking_code' => 'MRM-CC-1']);
        $this->createRepairOrderWithDeliveryJob($customer, $shop, $riderAgent, ['status' => 'PICKED_UP'], ['status' => 'IN_TRANSIT', 'tracking_code' => 'MRM-CC-2']);
        // 1 cancelled parent request with stale active job status (must NOT be counted)
        $this->createRepairOrderWithDeliveryJob($customer, $shop, $riderAgent, ['status' => 'CANCELLED'], ['status' => 'SCHEDULED', 'tracking_code' => 'MRM-CC-CANC']);
        // 1 completed trip (must NOT be counted as active)
        $this->createRepairOrderWithDeliveryJob($customer, $shop, $riderAgent, ['status' => 'COMPLETED'], ['status' => 'DELIVERED', 'tracking_code' => 'MRM-CC-DONE']);

        // Rider view on /support must say "2 Active" (not 3 or 4)
        $riderSupport = $this->actingAs($riderUser)->get('/support');
        $riderSupport->assertStatus(200);
        $riderSupport->assertSee('2 Active');
        $riderSupport->assertDontSee('3 Active');
        $riderSupport->assertDontSee('4 Active');

        // Admin view on /support must say "2 Active" (ignoring Direct Dispatch rows)
        $adminSupport = $this->actingAs($admin)->get('/support');
        $adminSupport->assertStatus(200);
        $adminSupport->assertSee('2 Active');
        $adminSupport->assertDontSee('3 Active');

        // Rider chat sidebar must show "2 Active" (excluding General Support & completed/cancelled)
        $chatPage = $this->actingAs($riderUser)->get("/support/rider-chat/{$riderAgent->id}");
        $chatPage->assertStatus(200);
        $chatPage->assertSee('2 Active');
        $chatPage->assertDontSee('3 Active');
        $chatPage->assertDontSee('4 Active');

        $chatJson = $this->actingAs($riderUser)->getJson("/support/rider-chat/{$riderAgent->id}");
        $chatJson->assertStatus(200)
            ->assertJsonPath('data.active_jobs_count', 2);
    }

    /** @test */
    public function bug_12_badge_label_matches_highlighted_canonical_stage_across_all_directions_and_purposes(): void
    {
        $customer = $this->createUser('customer', 'Stage Customer');
        [, , $shop] = $this->createVendorWithShop('Stage Shop');
        [$riderUser, $riderAgent] = $this->createApprovedCourier('Stage Rider');

        $matrix = [
            ['direction' => 'TO_SHOP', 'purpose' => 'REPAIR_PICKUP'],
            ['direction' => 'TO_CUSTOMER', 'purpose' => 'REPAIR_RETURN'],
            ['direction' => 'TO_CUSTOMER', 'purpose' => 'PARTS_DELIVERY'],
        ];

        $statuses = ['SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT', 'DELIVERED'];

        foreach ($matrix as $cfg) {
            foreach ($statuses as $status) {
                [, , $job] = $this->createRepairOrderWithDeliveryJob(
                    $customer,
                    $shop,
                    $riderAgent,
                    ['status' => 'PICKUP_SCHEDULED'],
                    [
                        'direction' => $cfg['direction'],
                        'shipment_purpose' => $cfg['purpose'],
                        'status' => $status,
                        'tracking_code' => 'MRM-STG-' . $cfg['direction'] . '-' . $status,
                    ]
                );

                $badge = DeliveryLifecycleService::milestoneLabel($job);
                $stages = DeliveryLifecycleService::canonicalStages($job);
                $activeStages = array_values(array_filter(
                    $stages,
                    fn (array $s) => $status === 'DELIVERED' ? $s['code'] === 'DELIVERED' : $s['state'] === 'current'
                ));

                $this->assertCount(1, $activeStages, "Expected exactly one active stage for {$cfg['purpose']} / {$status}");
                $this->assertSame(
                    $badge,
                    $activeStages[0]['label'],
                    "Badge '{$badge}' != stage '{$activeStages[0]['label']}' for {$cfg['direction']} / {$cfg['purpose']} / {$status}"
                );
            }
        }

        // Render check on both Jobs Queue and Order Details for DISPATCHED inbound pickup ("En Route to Customer")
        [, , $dispatchedJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $riderAgent,
            ['status' => 'PICKUP_SCHEDULED'],
            ['direction' => 'TO_SHOP', 'status' => 'DISPATCHED', 'tracking_code' => 'MRM-DISP-CHK']
        );

        $this->actingAs($riderUser)
            ->get('/delivery/jobs-queue')
            ->assertStatus(200)
            ->assertSee('En Route to Customer');

        $this->actingAs($riderUser)
            ->get("/delivery/order/{$dispatchedJob->id}")
            ->assertStatus(200)
            ->assertSee('En Route to Customer')
            ->assertSee('DISPATCHED');
    }

    /** @test */
    public function bug_27_delete_rider_with_in_custody_device_is_hard_blocked_and_never_resets_job(): void
    {
        $admin = $this->createUser('admin', 'Custody Guard Admin');
        $customer = $this->createUser('customer', 'Custody Guard Customer');
        [, , $shop] = $this->createVendorWithShop('Custody Guard Shop');

        foreach (['PICKED_UP', 'IN_TRANSIT'] as $idx => $custodyStatus) {
            [$riderUser, $riderAgent] = $this->createApprovedCourier("Custody Holder {$idx}");
            [, , $job] = $this->createRepairOrderWithDeliveryJob(
                $customer,
                $shop,
                $riderAgent,
                ['status' => 'PICKED_UP'],
                ['status' => $custodyStatus, 'tracking_code' => "MRM-HOLD-{$custodyStatus}"]
            );

            // Web DELETE blocked
            $this->actingAs($admin)
                ->delete("/admin/delivery-agents/{$riderAgent->id}")
                ->assertRedirect()
                ->assertSessionHas('error');

            // JSON DELETE returns 422
            $this->actingAs($admin)
                ->deleteJson("/admin/delivery-agents/{$riderAgent->id}")
                ->assertStatus(422)
                ->assertJsonFragment(['in_custody_codes' => ["MRM-HOLD-{$custodyStatus}"]]);

            $this->assertNotSoftDeleted('delivery_agents', ['id' => $riderAgent->id]);
            $this->assertTrue((bool) $riderUser->fresh()->is_active);
            $this->assertSame($riderAgent->id, $job->fresh()->delivery_agent_id);
            $this->assertSame($custodyStatus, $job->fresh()->status);
        }

        // Admin page disables delete button for in-custody holder
        $this->actingAs($admin)
            ->get('/admin/delivery-agents/pending')
            ->assertStatus(200)
            ->assertSee('Reassign in-custody trips first');
    }

    /** @test */
    public function bug_28_rider_application_requires_mandatory_documents_and_bicycle_exempts_license(): void
    {
        // Missing all documents on web motorcycle submission -> rejected
        $this->post('/delivery-agent/register', [
            'name' => 'No Docs Rider',
            'phone' => '01722334455',
            'personal_email' => 'nodocs.web@gmail.com',
            'nid_number' => '1993111222333',
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-111222-M',
        ])->assertSessionHasErrors(['profile_picture', 'nid_document', 'license_document']);

        $this->assertDatabaseMissing('delivery_agents', ['personal_email' => 'nodocs.web@gmail.com']);

        // Missing license_document on motorized scooter -> rejected
        $this->post('/delivery-agent/register', [
            'name' => 'No License Rider',
            'phone' => '01722334456',
            'personal_email' => 'nolicense.scooter@gmail.com',
            'nid_number' => '1993111222334',
            'vehicle_type' => 'scooter',
            'license_number' => 'DK-111222-S',
            'profile_picture' => $this->fakePngUpload('p.png'),
            'nid_document' => $this->fakePngUpload('n.png'),
        ])->assertSessionHasErrors(['license_document']);

        // JSON API bypass attempt without docs -> 422
        $customer = $this->createUser('customer', 'API NoDocs User');
        $this->actingAs($customer)
            ->postJson('/delivery-agent/register', [
                'name' => 'API NoDocs User',
                'phone' => '01722334457',
                'nid_number' => '1993111222335',
                'vehicle_type' => 'motorcycle',
                'license_number' => 'DK-111222-A',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['profile_picture', 'nid_document', 'license_document']);

        // Bicycle with profile + NID and NO license_document -> accepted
        $this->post('/logout');
        $this->post('/delivery-agent/register', [
            'name' => 'Bicycle Courier',
            'phone' => '01722334458',
            'personal_email' => 'bike.courier@gmail.com',
            'nid_number' => '1993111222336',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
            'profile_picture' => $this->fakePngUpload('bike-p.png'),
            'nid_document' => $this->fakePngUpload('bike-n.png'),
        ])->assertRedirect('/delivery/login');

        $bikeAgent = DeliveryAgent::where('personal_email', 'bike.courier@gmail.com')->firstOrFail();
        $this->assertNotNull($bikeAgent->profile_picture_url);
        $this->assertNotNull($bikeAgent->nid_document_url);
        $this->assertNull($bikeAgent->license_document_url);

        // Switching bicycle -> motorcycle on edit without uploading license_document -> blocked
        $this->post('/delivery-agent/status/send-otp', ['personal_email' => 'bike.courier@gmail.com']);
        $this->post('/delivery-agent/status/verify-otp', [
            'personal_email' => 'bike.courier@gmail.com',
            'otp' => $bikeAgent->fresh()->status_otp_code,
        ]);

        $this->post('/delivery-agent/edit', [
            'name' => 'Bicycle Courier',
            'phone' => '01722334458',
            'nid_number' => '1993111222336',
            'vehicle_type' => 'motorcycle',
            'license_number' => 'DK-BIKE-UP',
        ])->assertSessionHasErrors(['license_document']);
    }

    /** @test */
    public function bug_29_rider_wallet_withdrawal_is_blocked_while_holding_unremitted_cod_cash(): void
    {
        $customer = $this->createUser('customer', 'COD Cash Customer');
        [, , $shop] = $this->createVendorWithShop('COD Cash Shop');
        [$riderUser, $riderAgent] = $this->createApprovedCourier('COD Rider');

        [, , $codJob] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $riderAgent,
            ['status' => 'COMPLETED'],
            [
                'status' => 'DELIVERED',
                'is_cod' => true,
                'cod_amount' => 2400.00,
                'cod_collected_at' => now(),
                'cod_remitted_at' => null,
                'tracking_code' => 'MRM-COD-LOCK',
            ]
        );

        RiderEarnings::create([
            'delivery_agent_id' => $riderAgent->id,
            'delivery_job_id' => $codJob->id,
            'trip_fee' => 750.00,
            'bonus_amount' => 0.00,
            'total_earned' => 750.00,
            'payout_status' => 'unpaid',
        ]);

        // Earnings view shows lock banner and disabled Withdraw button
        $page = $this->actingAs($riderUser)->get('/delivery/earnings');
        $page->assertStatus(200);
        $page->assertSee('Withdrawal locked: remit');
        $page->assertSee('2,400.00');
        $page->assertSee('aria-disabled="true"', false);

        // Direct web & JSON POST to /delivery/payout/request blocked
        $this->actingAs($riderUser)
            ->post('/delivery/payout/request', [
                'payout_method' => 'BKASH',
                'payout_account_number' => '01733445566',
            ])
            ->assertRedirect('/delivery/earnings')
            ->assertSessionHas('error');

        $this->actingAs($riderUser)
            ->postJson('/delivery/payout/request', [
                'payout_method' => 'BKASH',
                'payout_account_number' => '01733445566',
            ])
            ->assertStatus(422)
            ->assertJsonPath('cod_cash_held', 2400);

        $this->assertDatabaseCount('vendor_payouts', 0);

        // Once COD is remitted to Meramot, withdrawal succeeds
        $codJob->update(['cod_remitted_at' => now()]);

        $this->actingAs($riderUser)
            ->post('/delivery/payout/request', [
                'payout_method' => 'BKASH',
                'payout_account_number' => '01733445566',
            ])
            ->assertRedirect('/delivery/earnings')
            ->assertSessionHas('success');

        $this->assertDatabaseHas('vendor_payouts', [
            'delivery_agent_id' => $riderAgent->id,
            'amount' => 750.00,
            'status' => 'PENDING',
        ]);
    }

    /** @test */
    public function bug_30_admin_can_reassign_blocked_rider_jobs_preserving_custody_and_enforcing_guards(): void
    {
        $admin = $this->createUser('admin', 'Reassign Admin');
        $customer = $this->createUser('customer', 'Reassign Customer');
        [, , $shop] = $this->createVendorWithShop('Reassign Shop');

        [, $blockedAgent] = $this->createApprovedCourier('Blocked Source Rider');
        [$targetUser, $targetAgent] = $this->createApprovedCourier('Healthy Target Rider');
        [, $suspendedAgent] = $this->createApprovedCourier('Suspended Target Rider');
        $suspendedAgent->update(['status' => 'SUSPENDED', 'is_active' => false]);

        [, , $job] = $this->createRepairOrderWithDeliveryJob(
            $customer,
            $shop,
            $blockedAgent,
            ['status' => 'PICKED_UP'],
            [
                'status' => 'IN_TRANSIT',
                'tracking_code' => 'MRM-REASN-1',
                'pickup_otp' => '4321',
                'dropoff_otp' => '8765',
            ]
        );

        // Block source rider -> IN_TRANSIT job remains assigned for recovery
        $this->actingAs($admin)->post("/admin/delivery-agents/{$blockedAgent->id}/block")->assertRedirect();

        // Admin page renders Trips Requiring Rider Reassignment + button
        $desk = $this->actingAs($admin)->get('/admin/delivery-agents/pending');
        $desk->assertStatus(200);
        $desk->assertSee('Trips Requiring Rider Reassignment');
        $desk->assertSee('MRM-REASN-1');
        $desk->assertSee('Reassign Rider');

        // Guards: non-admin forbidden; same rider & suspended rider rejected
        $this->actingAs($customer)
            ->post("/admin/delivery-jobs/{$job->id}/reassign", ['target_agent_id' => $targetAgent->id])
            ->assertStatus(403);

        $this->actingAs($admin)
            ->postJson("/admin/delivery-jobs/{$job->id}/reassign", ['target_agent_id' => $blockedAgent->id])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->postJson("/admin/delivery-jobs/{$job->id}/reassign", ['target_agent_id' => $suspendedAgent->id])
            ->assertStatus(422);

        // Valid reassignment transfers custody preserving IN_TRANSIT & OTPs
        $resp = $this->actingAs($admin)
            ->postJson("/admin/delivery-jobs/{$job->id}/reassign", [
                'target_agent_id' => $targetAgent->id,
                'reason' => 'Rider blocked mid-trip',
            ]);
        $resp->assertStatus(200)
            ->assertJsonPath('data.delivery_agent_id', $targetAgent->id)
            ->assertJsonPath('data.status', 'IN_TRANSIT');

        $job->refresh();
        $this->assertSame($targetAgent->id, $job->delivery_agent_id);
        $this->assertSame('IN_TRANSIT', $job->status);
        $this->assertSame('4321', $job->pickup_otp);
        $this->assertSame('8765', $job->dropoff_otp);
        $this->assertSame('BUSY', $targetAgent->fresh()->status);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'delivery_job_reassigned',
            'target_resource' => "delivery_jobs:{$job->id}",
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $targetUser->id,
            'type' => 'delivery_reassigned',
        ]);

        // Re-check Admin page no longer shows stuck panel
        $this->actingAs($admin)
            ->get('/admin/delivery-agents/pending')
            ->assertStatus(200)
            ->assertDontSee('Trips Requiring Rider Reassignment');
    }

    /** @test */
    public function bug_31_rider_application_enforces_unique_normalized_bd_phone_and_realistic_name(): void
    {
        // Canonical BD phone formats
        $this->assertSame('01711223344', \App\Support\InputSanitizer::canonicalBdPhone('+880 1711-223344'));
        $this->assertSame('01711223344', \App\Support\InputSanitizer::canonicalBdPhone('8801711223344'));
        $this->assertSame('01711223344', \App\Support\InputSanitizer::canonicalBdPhone('008801711223344'));
        $this->assertSame('01711223344', \App\Support\InputSanitizer::canonicalBdPhone('০১৭১১-২২৩৩৪৪'));

        // Valid realistic names (English & Bangla)
        foreach (['Md. Nafiul Islam', 'Kamal Hossain', 'Md. Al-Amin', 'S. M. Rahim', 'রহিম উদ্দিন', 'মো. নাফিউল ইসলাম'] as $goodName) {
            $this->assertTrue(\App\Support\InputSanitizer::isValidPersonName($goodName), "Should accept valid name: {$goodName}");
        }

        // Invalid names (digits, symbols, mash, repeated chars, vowel-less, placeholder)
        $badNames = ['12345', 'Kamal123', '@Kamal!', 'asdfghj', 'qwerty', 'zxcvbn', 'aaaaa', 'Test User', 'bcdfgh', 'রহিম১২৩', 'ab'];
        foreach ($badNames as $idx => $badName) {
            $this->assertFalse(\App\Support\InputSanitizer::isValidPersonName($badName), "Should reject invalid name: {$badName}");
            if ($idx > 0 && $idx % 8 === 0) {
                $this->travel(2)->minutes();
            }
            $this->post('/delivery-agent/register', [
                'name' => $badName,
                'phone' => '01744556677',
                'personal_email' => 'badname.' . md5($badName) . '@gmail.com',
                'nid_number' => '1991112223334',
                'vehicle_type' => 'bicycle',
                'license_number' => 'N/A',
                'profile_picture' => $this->fakePngUpload('bp.png'),
                'nid_document' => $this->fakePngUpload('bn.png'),
            ])->assertSessionHasErrors('name');
        }

        // Advance past the 10/min delivery_register throttle window for duplicate-phone checks
        $this->travel(2)->minutes();

        // Register first applicant using +880 formatting -> stored as canonical 01755667788
        $this->post('/delivery-agent/register', [
            'name' => 'Md. Nafiul Islam',
            'phone' => '+880 1755-667788',
            'personal_email' => 'nafiul.phone1@gmail.com',
            'nid_number' => '1992223334441',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
            'profile_picture' => $this->fakePngUpload('p1.png'),
            'nid_document' => $this->fakePngUpload('n1.png'),
        ])->assertRedirect('/delivery/login');

        $first = DeliveryAgent::where('personal_email', 'nafiul.phone1@gmail.com')->firstOrFail();
        $this->assertSame('01755667788', $first->applicant_phone);

        // Duplicate phone variants rejected
        foreach (['01755667788', '8801755667788', '008801755667788', '০১৭৫৫-৬৬৭৭৮৮'] as $idx => $dupPhone) {
            $this->post('/delivery-agent/register', [
                'name' => 'Md. Al-Amin',
                'phone' => $dupPhone,
                'personal_email' => "dupphone{$idx}@gmail.com",
                'nid_number' => '199222333445' . $idx,
                'vehicle_type' => 'bicycle',
                'license_number' => 'N/A',
                'profile_picture' => $this->fakePngUpload("dp{$idx}.png"),
                'nid_document' => $this->fakePngUpload("dn{$idx}.png"),
            ])->assertSessionHasErrors('phone');
        }

        // Soft-deleted phone remains blocked
        $first->delete();
        $this->post('/delivery-agent/register', [
            'name' => 'S. M. Rahim',
            'phone' => '01755667788',
            'personal_email' => 'dupphone.trashed@gmail.com',
            'nid_number' => '1992223334499',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
            'profile_picture' => $this->fakePngUpload('tp.png'),
            'nid_document' => $this->fakePngUpload('tn.png'),
        ])->assertSessionHasErrors('phone');

        // Self-edit allowed to keep own phone, blocked from switching to another rider's phone
        $this->post('/delivery-agent/register', [
            'name' => 'S. M. Rahim',
            'phone' => '01766778899',
            'personal_email' => 'rahim.self@gmail.com',
            'nid_number' => '1992223334488',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
            'profile_picture' => $this->fakePngUpload('rp.png'),
            'nid_document' => $this->fakePngUpload('rn.png'),
        ])->assertRedirect('/delivery/login');

        $second = DeliveryAgent::where('personal_email', 'rahim.self@gmail.com')->firstOrFail();
        $this->post('/delivery-agent/status/send-otp', ['personal_email' => 'rahim.self@gmail.com']);
        $this->post('/delivery-agent/status/verify-otp', [
            'personal_email' => 'rahim.self@gmail.com',
            'otp' => $second->fresh()->status_otp_code,
        ]);

        // Keeping own phone succeeds
        $this->post('/delivery-agent/edit', [
            'name' => 'S. M. Rahim',
            'phone' => '+880 1766-778899',
            'nid_number' => '1992223334488',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
        ])->assertRedirect('/delivery-agent/status');

        // Switching to first rider's phone blocked
        $this->post('/delivery-agent/edit', [
            'name' => 'S. M. Rahim',
            'phone' => '01755667788',
            'nid_number' => '1992223334488',
            'vehicle_type' => 'bicycle',
            'license_number' => 'N/A',
        ])->assertSessionHasErrors('phone');
    }
}
