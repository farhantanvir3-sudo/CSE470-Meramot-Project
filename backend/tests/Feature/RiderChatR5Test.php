<?php

namespace Tests\Feature;

use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\RiderChatMessage;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\RealtimeBroadcastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RiderChatR5Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        RealtimeBroadcastService::resetFake();
        parent::tearDown();
    }

    private function configureFakePusherInTesting(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.allow_in_testing' => true,
            'broadcasting.connections.pusher.key' => 'test_public_key_r5',
            'broadcasting.connections.pusher.secret' => 'test_secret_r5_never_leak',
            'broadcasting.connections.pusher.app_id' => '998877',
            'broadcasting.connections.pusher.options.cluster' => 'ap2',
            'broadcasting.connections.pusher.options.host' => '',
        ]);
    }

    private function createUser(string $role, string $name = 'Test User'): User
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

    private function createVendorWithShop(string $shopName = 'R5 Repair Workshop'): array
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
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_address' => 'Road 11, Banani, Dhaka',
            'categories' => ['IN_SHOP_REPAIR', 'COURIER_PICKUP'],
            'courier_pickup' => true,
            'in_shop_repair' => true,
            'commission_rate' => 8.0,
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
            'supports_pickup' => true,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ]);

        return [$vendorUser, $profile, $shop];
    }

    private function createRider(
        string $registrationStatus = 'APPROVED',
        bool $isActive = true,
        string $name = 'Courier Rider',
        ?string $status = null
    ): array {
        $riderUser = $this->createUser('delivery_agent', $name);

        $agent = DeliveryAgent::create([
            'user_id' => $riderUser->id,
            'applicant_name' => $riderUser->name,
            'applicant_phone' => $riderUser->phone,
            'personal_email' => $riderUser->email,
            'company_email' => 'courier-' . uniqid() . '@meramot.demo',
            'nid_number' => (string) random_int(1000000000, 9999999999),
            'vehicle_type' => 'Motorcycle',
            'license_number' => 'DH-' . random_int(100000, 999999),
            'registration_status' => $registrationStatus,
            'status' => $status ?? ($isActive ? 'AVAILABLE' : 'SUSPENDED'),
            'is_active' => $isActive,
            'approved_at' => $registrationStatus === 'APPROVED' ? now() : null,
            'current_latitude' => 23.7900,
            'current_longitude' => 90.4050,
            'total_earnings' => 0.00,
        ]);

        return [$riderUser, $agent];
    }

    private function createAssignedOrderWithDeliveryJob(
        User $customer,
        RepairShop $shop,
        ?DeliveryAgent $agent,
        string $deliveryStatus = 'IN_TRANSIT',
        string $requestStatus = RepairRequest::STATUS_OUT_FOR_DELIVERY
    ): array {
        $repairRequest = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'order_archetype' => 'DIRECT_SERVICE_PACKAGE',
            'requested_shop_id' => $shop->id,
            'title' => 'MacBook Pro Display Service',
            'description' => 'Courier logistics repair order.',
            'device_type' => 'Laptop',
            'brand' => 'Apple',
            'model_name' => 'MacBook Pro 14',
            'mode' => 'CHECKUP_AND_REPAIR',
            'status' => $requestStatus,
            'preferred_pickup' => true,
            'preferred_service_type' => 'pickup_dropoff',
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'pickup_address' => 'House 12, Road 11, Banani, Dhaka',
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
            'contact_phone' => $customer->phone,
        ]);

        $repairJob = RepairJob::create([
            'repair_request_id' => $repairRequest->id,
            'shop_id' => $shop->id,
            'status' => 'REPAIRING',
            'final_quoted_amount' => 4500.00,
        ]);

        $deliveryJob = DeliveryJob::create([
            'repair_request_id' => $repairRequest->id,
            'repair_job_id' => $repairJob->id,
            'delivery_agent_id' => $agent?->id,
            'direction' => 'TO_CUSTOMER',
            'type' => 'REGULAR',
            'status' => $deliveryStatus,
            'tracking_code' => 'MRM-DLV-' . strtoupper(Str::random(6)),
            'rider_name' => $agent?->applicant_name,
            'rider_phone' => $agent?->applicant_phone,
            'pickup_address' => $shop->address,
            'dropoff_address' => 'House 12, Road 11, Banani, Dhaka',
            'fee' => 120.00,
        ]);

        return [$repairRequest, $repairJob, $deliveryJob];
    }

    /** @test */
    public function guests_are_blocked_from_rider_chat_web_and_api_endpoints(): void
    {
        [, $agent] = $this->createRider();

        $this->get("/support/rider-chat/{$agent->id}")
            ->assertStatus(302)
            ->assertRedirect(route('login'));

        $this->post('/support/rider-chat/send', [
            'rider_id' => $agent->id,
            'message' => 'Hello rider',
        ])->assertStatus(302)->assertRedirect(route('login'));

        $this->postJson('/api/support/rider-chat/send', [
            'rider_id' => $agent->id,
            'message' => 'Hello rider from API',
        ])->assertStatus(401);
    }

    /** @test */
    public function admin_can_view_zero_job_rider_send_messages_and_broadcast_via_pusher(): void
    {
        $this->configureFakePusherInTesting();

        $admin = $this->createUser('admin', 'Meramot Dispatch Admin');
        [$riderUser, $agent] = $this->createRider('APPROVED', true, 'Zero Job Rider');

        $captured = [];
        RealtimeBroadcastService::fakeUsing(function (array $channels, string $event, array $payload) use (&$captured) {
            $captured[] = compact('channels', 'event', 'payload');
        });

        // Admin can open chat for a rider with zero delivery jobs
        $this->actingAs($admin)
            ->get("/support/rider-chat/{$agent->id}")
            ->assertStatus(200);

        // Missing rider returns 404
        $this->actingAs($admin)
            ->get('/support/rider-chat/999999')
            ->assertStatus(404);

        // Admin sends general support message via JSON API (delivery_job_id = null)
        $apiResponse = $this->actingAs($admin)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'message' => 'Welcome aboard! Please stay online in Banani zone.',
            ])
            ->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'delivery_job_id' => null,
                    'rider_id' => $agent->id,
                    'sender_user_id' => $admin->id,
                    'sender_role' => 'ADMIN',
                    'recipient_user_id' => $riderUser->id,
                    'message' => 'Welcome aboard! Please stay online in Banani zone.',
                ],
            ]);

        $msgId = $apiResponse->json('data.id');
        $this->assertDatabaseHas('rider_chat_messages', [
            'id' => $msgId,
            'delivery_job_id' => null,
            'sender_user_id' => $admin->id,
            'sender_role' => 'ADMIN',
            'recipient_user_id' => $riderUser->id,
            'message' => 'Welcome aboard! Please stay online in Banani zone.',
        ]);

        // Assert Pusher trigger targeted private-rider-support.{riderId} and private-user.{recipientId}
        $this->assertNotEmpty($captured);
        $broadcastChannels = collect($captured)->flatMap(fn ($c) => $c['channels'])->unique()->values()->all();
        $broadcastEvents = collect($captured)->pluck('event')->all();
        $this->assertContains("private-rider-support.{$agent->id}", $broadcastChannels);
        $this->assertContains("private-user.{$riderUser->id}", $broadcastChannels);
        $this->assertContains('rider-chat.message', $broadcastEvents);

        // Admin can also send via web POST and get redirect
        $captured = [];
        $this->actingAs($admin)
            ->post('/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'message' => 'Web dispatch follow-up.',
            ])
            ->assertStatus(302);

        $this->assertDatabaseHas('rider_chat_messages', [
            'delivery_job_id' => null,
            'sender_user_id' => $admin->id,
            'recipient_user_id' => $riderUser->id,
            'message' => 'Web dispatch follow-up.',
        ]);
        $this->assertNotEmpty($captured);
    }

    /** @test */
    public function approved_active_rider_can_chat_with_admin_customer_and_vendor_while_unauthorized_or_inactive_riders_are_rejected(): void
    {
        $this->configureFakePusherInTesting();

        $admin = $this->createUser('admin', 'Meramot Support');
        $customer = $this->createUser('customer', 'Order Customer');
        $strangerCustomer = $this->createUser('customer', 'Stranger Customer');
        [$vendorUser, , $shop] = $this->createVendorWithShop('Dhaka Repair Hub');
        [$riderUser, $agent] = $this->createRider('APPROVED', true, 'Active Rider');
        [$otherRiderUser, $otherAgent] = $this->createRider('APPROVED', true, 'Other Rider');
        [$pendingRiderUser, $pendingAgent] = $this->createRider('PENDING', true, 'Pending Rider');
        [$inactiveRiderUser, $inactiveAgent] = $this->createRider('APPROVED', false, 'Suspended Rider');

        [, , $activeJob] = $this->createAssignedOrderWithDeliveryJob($customer, $shop, $agent, 'IN_TRANSIT');

        $captured = [];
        RealtimeBroadcastService::fakeUsing(function (array $channels, string $event, array $payload) use (&$captured) {
            $captured[] = compact('channels', 'event', 'payload');
        });

        // Approved active rider views own thread
        $this->actingAs($riderUser)
            ->get("/support/rider-chat/{$agent->id}")
            ->assertStatus(200);

        // Rider replies to Admin (no job required)
        $this->actingAs($riderUser)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'recipient_role' => 'ADMIN',
                'message' => 'Heading to pickup zone now.',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.sender_role', 'DELIVERY')
            ->assertJsonPath('data.delivery_job_id', null);

        // Rider messages active job's Customer -> pair-scoped channel
        $captured = [];
        $minCU = min($riderUser->id, $customer->id);
        $maxCU = max($riderUser->id, $customer->id);
        $this->actingAs($riderUser)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $activeJob->id,
                'recipient_role' => 'CUSTOMER',
                'message' => 'Arriving at Banani gate in 5 mins.',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.delivery_job_id', $activeJob->id)
            ->assertJsonPath('data.recipient_user_id', $customer->id);

        $custChannels = collect($captured)->flatMap(fn ($c) => $c['channels'])->all();
        $this->assertContains("private-rider-chat.{$activeJob->id}.{$minCU}.{$maxCU}", $custChannels);
        $this->assertContains("private-user.{$customer->id}", $custChannels);

        // Rider messages active job's Vendor -> pair-scoped channel
        $captured = [];
        $minVU = min($riderUser->id, $vendorUser->id);
        $maxVU = max($riderUser->id, $vendorUser->id);
        $this->actingAs($riderUser)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $activeJob->id,
                'recipient_role' => 'VENDOR',
                'message' => 'Collected parcel from workshop counter.',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.delivery_job_id', $activeJob->id)
            ->assertJsonPath('data.recipient_user_id', $vendorUser->id);

        $vendorChannels = collect($captured)->flatMap(fn ($c) => $c['channels'])->all();
        $this->assertContains("private-rider-chat.{$activeJob->id}.{$minVU}.{$maxVU}", $vendorChannels);
        $this->assertContains("private-user.{$vendorUser->id}", $vendorChannels);

        // Rider cannot view or send on another rider's chat
        $this->actingAs($riderUser)->get("/support/rider-chat/{$otherAgent->id}")->assertStatus(403);
        $this->actingAs($riderUser)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $otherAgent->id,
            'message' => 'Spoofing other rider',
        ])->assertStatus(403);

        // Rider cannot target an invalid/unrelated recipient on a job
        $this->actingAs($riderUser)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $agent->id,
            'delivery_job_id' => $activeJob->id,
            'recipient_user_id' => $strangerCustomer->id,
            'message' => 'Should be rejected for unrelated user',
        ])->assertStatus(403);

        // Unapproved or inactive riders are rejected (403)
        $this->actingAs($pendingRiderUser)->get("/support/rider-chat/{$pendingAgent->id}")->assertStatus(403);
        $this->actingAs($pendingRiderUser)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $pendingAgent->id,
            'message' => 'Pending rider message',
        ])->assertStatus(403);

        $this->actingAs($inactiveRiderUser)->get("/support/rider-chat/{$inactiveAgent->id}")->assertStatus(403);
        $this->actingAs($inactiveRiderUser)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $inactiveAgent->id,
            'message' => 'Inactive rider message',
        ])->assertStatus(403);
    }

    /** @test */
    public function customer_and_vendor_require_active_assigned_jobs_and_threads_remain_strictly_isolated(): void
    {
        $this->configureFakePusherInTesting();

        $admin = $this->createUser('admin', 'Meramot Admin');
        $customer = $this->createUser('customer', 'Legit Customer');
        $otherCustomer = $this->createUser('customer', 'Other Customer');
        [$vendorUser, , $shop] = $this->createVendorWithShop('Legit Shop');
        [$otherVendorUser, , $otherShop] = $this->createVendorWithShop('Other Shop');
        [$riderUser, $agent] = $this->createRider('APPROVED', true, 'Shared Rider');

        [, , $activeJob] = $this->createAssignedOrderWithDeliveryJob($customer, $shop, $agent, 'PICKED_UP');
        [, , $unassignedJob] = $this->createAssignedOrderWithDeliveryJob($otherCustomer, $otherShop, null, 'PENDING');
        [, , $deliveredJob] = $this->createAssignedOrderWithDeliveryJob(
            $otherCustomer,
            $otherShop,
            $agent,
            'DELIVERED',
            RepairRequest::STATUS_COMPLETED
        );
        [, , $cancelledJob] = $this->createAssignedOrderWithDeliveryJob(
            $otherCustomer,
            $otherShop,
            $agent,
            'CANCELLED',
            RepairRequest::STATUS_CANCELLED
        );

        // Customer can view & send on own active assigned job
        $this->actingAs($customer)
            ->get("/support/rider-chat/{$agent->id}?delivery_job_id={$activeJob->id}")
            ->assertStatus(200);

        $this->actingAs($customer)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $activeJob->id,
                'message' => 'CUSTOMER_SECRET_LINE: Please ring doorbell twice.',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.sender_role', 'CUSTOMER')
            ->assertJsonPath('data.recipient_user_id', $riderUser->id);

        // Vendor can view & send on own shop's active assigned job
        $this->actingAs($vendorUser)
            ->get("/support/rider-chat/{$agent->id}?delivery_job_id={$activeJob->id}")
            ->assertStatus(200);

        $this->actingAs($vendorUser)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $activeJob->id,
                'message' => 'VENDOR_SECRET_LINE: Handle display flex cable gently.',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.sender_role', 'VENDOR')
            ->assertJsonPath('data.recipient_user_id', $riderUser->id);

        // Admin sends a message on the exact same delivery_job_id
        $this->actingAs($admin)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $activeJob->id,
                'message' => 'ADMIN_SECRET_LINE: Priority SLA dispatch check.',
            ])
            ->assertStatus(201);

        // Thread Isolation: Customer must NEVER see Vendor<->Rider or Admin<->Rider messages on the same job
        $customerPage = $this->actingAs($customer)
            ->get("/support/rider-chat/{$agent->id}?delivery_job_id={$activeJob->id}")
            ->assertStatus(200);
        $customerPage->assertSee('CUSTOMER_SECRET_LINE: Please ring doorbell twice.');
        $customerPage->assertDontSee('VENDOR_SECRET_LINE: Handle display flex cable gently.');
        $customerPage->assertDontSee('ADMIN_SECRET_LINE: Priority SLA dispatch check.');

        $customerFeed = $this->actingAs($customer)
            ->getJson("/support/rider-chat/{$agent->id}/messages?delivery_job_id={$activeJob->id}")
            ->assertStatus(200);
        $customerFeedText = json_encode($customerFeed->json());
        $this->assertStringContainsString('CUSTOMER_SECRET_LINE', $customerFeedText);
        $this->assertStringNotContainsString('VENDOR_SECRET_LINE', $customerFeedText);
        $this->assertStringNotContainsString('ADMIN_SECRET_LINE', $customerFeedText);

        // Thread Isolation: Vendor must NEVER see Customer<->Rider or Admin<->Rider messages
        $vendorFeed = $this->actingAs($vendorUser)
            ->getJson("/support/rider-chat/{$agent->id}/messages?delivery_job_id={$activeJob->id}")
            ->assertStatus(200);
        $vendorFeedText = json_encode($vendorFeed->json());
        $this->assertStringContainsString('VENDOR_SECRET_LINE', $vendorFeedText);
        $this->assertStringNotContainsString('CUSTOMER_SECRET_LINE', $vendorFeedText);
        $this->assertStringNotContainsString('ADMIN_SECRET_LINE', $vendorFeedText);

        // Reject unassigned job, terminal jobs (DELIVERED / CANCELLED), and cross-tenant jobs with 403
        $this->actingAs($otherCustomer)->get("/support/rider-chat/{$unassignedJob->id}")->assertStatus(403);
        $this->actingAs($otherCustomer)->get("/support/rider-chat/{$agent->id}?delivery_job_id={$deliveredJob->id}")->assertStatus(403);
        $this->actingAs($otherCustomer)->get("/support/rider-chat/{$agent->id}?delivery_job_id={$cancelledJob->id}")->assertStatus(403);
        $this->actingAs($otherCustomer)->get("/support/rider-chat/{$agent->id}?delivery_job_id={$activeJob->id}")->assertStatus(403);
        $this->actingAs($otherCustomer)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $agent->id,
            'delivery_job_id' => $activeJob->id,
            'message' => 'Cross customer hijack',
        ])->assertStatus(403);
        $this->actingAs($otherCustomer)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $agent->id,
            'delivery_job_id' => $deliveredJob->id,
            'message' => 'Terminal job message',
        ])->assertStatus(403);

        // Cross-vendor / inactive vendor rejections (403)
        $this->actingAs($otherVendorUser)->get("/support/rider-chat/{$agent->id}?delivery_job_id={$activeJob->id}")->assertStatus(403);
        $this->actingAs($otherVendorUser)->get("/support/rider-chat/{$agent->id}?delivery_job_id={$deliveredJob->id}")->assertStatus(403);
        $this->actingAs($otherVendorUser)->postJson('/api/support/rider-chat/send', [
            'rider_id' => $agent->id,
            'delivery_job_id' => $activeJob->id,
            'message' => 'Cross vendor hijack',
        ])->assertStatus(403);
    }

    /** @test */
    public function realtime_auth_authorizes_pair_scoped_and_support_channels_strictly_and_unassigned_job_send_returns_422(): void
    {
        $this->configureFakePusherInTesting();

        $admin = $this->createUser('admin', 'Realtime Admin');
        $customer = $this->createUser('customer', 'Realtime Customer');
        $stranger = $this->createUser('customer', 'Eavesdropper');
        [$vendorUser, , $shop] = $this->createVendorWithShop('Realtime Shop');
        [$otherVendorUser] = $this->createVendorWithShop('Eavesdropper Shop');
        [$riderUser, $agent] = $this->createRider('APPROVED', true, 'Realtime Rider');
        [$otherRiderUser] = $this->createRider('APPROVED', true, 'Eavesdropper Rider');

        [, , $activeJob] = $this->createAssignedOrderWithDeliveryJob($customer, $shop, $agent, 'IN_TRANSIT');
        [, , $unassignedJob] = $this->createAssignedOrderWithDeliveryJob($customer, $shop, null, 'PENDING');
        [, , $terminalJob] = $this->createAssignedOrderWithDeliveryJob(
            $customer,
            $shop,
            $agent,
            'DELIVERED',
            RepairRequest::STATUS_COMPLETED
        );

        $socketId = '12345.67890';
        $supportChannel = "private-rider-support.{$agent->id}";

        // private-rider-support.{riderId}
        $this->actingAs($admin)->postJson('/realtime/auth', ['channel_name' => $supportChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($riderUser)->postJson('/realtime/auth', ['channel_name' => $supportChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($otherRiderUser)->postJson('/realtime/auth', ['channel_name' => $supportChannel, 'socket_id' => $socketId])->assertStatus(403);
        $this->actingAs($customer)->postJson('/realtime/auth', ['channel_name' => $supportChannel, 'socket_id' => $socketId])->assertStatus(403);
        $this->actingAs($vendorUser)->postJson('/realtime/auth', ['channel_name' => $supportChannel, 'socket_id' => $socketId])->assertStatus(403);

        // Pair-scoped Customer<->Rider channel
        $minCU = min($customer->id, $riderUser->id);
        $maxCU = max($customer->id, $riderUser->id);
        $customerPairChannel = "private-rider-chat.{$activeJob->id}.{$minCU}.{$maxCU}";

        $this->actingAs($customer)->postJson('/realtime/auth', ['channel_name' => $customerPairChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($riderUser)->postJson('/realtime/auth', ['channel_name' => $customerPairChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($admin)->postJson('/realtime/auth', ['channel_name' => $customerPairChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($vendorUser)->postJson('/realtime/auth', ['channel_name' => $customerPairChannel, 'socket_id' => $socketId])->assertStatus(403);
        $this->actingAs($stranger)->postJson('/realtime/auth', ['channel_name' => $customerPairChannel, 'socket_id' => $socketId])->assertStatus(403);
        $this->actingAs($otherRiderUser)->postJson('/realtime/auth', ['channel_name' => $customerPairChannel, 'socket_id' => $socketId])->assertStatus(403);

        // Pair-scoped Vendor<->Rider channel
        $minVU = min($vendorUser->id, $riderUser->id);
        $maxVU = max($vendorUser->id, $riderUser->id);
        $vendorPairChannel = "private-rider-chat.{$activeJob->id}.{$minVU}.{$maxVU}";

        $this->actingAs($vendorUser)->postJson('/realtime/auth', ['channel_name' => $vendorPairChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($riderUser)->postJson('/realtime/auth', ['channel_name' => $vendorPairChannel, 'socket_id' => $socketId])->assertStatus(200);
        $this->actingAs($customer)->postJson('/realtime/auth', ['channel_name' => $vendorPairChannel, 'socket_id' => $socketId])->assertStatus(403);
        $this->actingAs($otherVendorUser)->postJson('/realtime/auth', ['channel_name' => $vendorPairChannel, 'socket_id' => $socketId])->assertStatus(403);

        // Terminal job channel rejected for customer/vendor
        $terminalChannel = "private-rider-chat.{$terminalJob->id}.{$minCU}.{$maxCU}";
        $this->actingAs($customer)->postJson('/realtime/auth', ['channel_name' => $terminalChannel, 'socket_id' => $socketId])->assertStatus(403);

        // Unassigned delivery_job_id sent to sendMessage returns 422
        $this->actingAs($admin)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $unassignedJob->id,
                'message' => 'Trying to attach message to unassigned job',
            ])
            ->assertStatus(422);

        $this->actingAs($riderUser)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $agent->id,
                'delivery_job_id' => $unassignedJob->id,
                'message' => 'Rider trying unassigned job',
            ])
            ->assertStatus(422);
    }

    /** @test */
    public function suspended_approved_active_rider_is_rejected_with_403_across_chat_send_and_realtime_auth(): void
    {
        $this->configureFakePusherInTesting();

        $customer = $this->createUser('customer', 'Suspended Rider Customer');
        [$vendorUser, , $shop] = $this->createVendorWithShop('Suspended Rider Shop');
        [$suspendedUser, $suspendedAgent] = $this->createRider('APPROVED', true, 'Suspended Status Rider', 'SUSPENDED');
        [, , $job] = $this->createAssignedOrderWithDeliveryJob($customer, $shop, $suspendedAgent, 'IN_TRANSIT');

        $this->actingAs($suspendedUser)
            ->get("/support/rider-chat/{$suspendedAgent->id}")
            ->assertStatus(403);

        $this->actingAs($suspendedUser)
            ->getJson("/support/rider-chat/{$suspendedAgent->id}/messages")
            ->assertStatus(403);

        $this->actingAs($suspendedUser)
            ->postJson('/api/support/rider-chat/send', [
                'rider_id' => $suspendedAgent->id,
                'message' => 'Suspended rider attempt',
            ])
            ->assertStatus(403);

        $this->actingAs($suspendedUser)
            ->post('/support/rider-chat/send', [
                'rider_id' => $suspendedAgent->id,
                'delivery_job_id' => $job->id,
                'recipient_role' => 'CUSTOMER',
                'message' => 'Suspended rider web attempt',
            ])
            ->assertStatus(403);

        $minCU = min($suspendedUser->id, $customer->id);
        $maxCU = max($suspendedUser->id, $customer->id);

        $this->actingAs($suspendedUser)
            ->postJson('/realtime/auth', [
                'channel_name' => "private-rider-support.{$suspendedAgent->id}",
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(403);

        $this->actingAs($suspendedUser)
            ->postJson('/realtime/auth', [
                'channel_name' => "private-rider-chat.{$job->id}.{$minCU}.{$maxCU}",
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(403);
    }
}
