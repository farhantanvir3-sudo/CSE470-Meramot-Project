<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Services\RealtimeBroadcastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PusherRealtimeBroadcastTest extends TestCase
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
            'broadcasting.connections.pusher.key' => 'test_public_key_123',
            'broadcasting.connections.pusher.secret' => 'super_secret_should_never_leak',
            'broadcasting.connections.pusher.app_id' => '999999',
            'broadcasting.connections.pusher.options.cluster' => 'ap2',
            'broadcasting.connections.pusher.options.host' => '',
        ]);
    }

    /** @test */
    public function realtime_js_asset_is_served_cleanly(): void
    {
        $res = $this->get('/js/realtime.js')->assertStatus(200);
        $this->assertStringContainsString('MeramotRealtime', $res->getContent());
        $this->assertStringContainsString('/realtime/auth', $res->getContent());
    }

    /** @test */
    public function private_channel_auth_enforces_user_and_role_boundaries(): void
    {
        $this->configureFakePusherInTesting();

        $customer = (new User())->forceFill([
            'name' => 'Realtime Customer',
            'email' => 'rt.customer@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $customer->save();

        $admin = (new User())->forceFill([
            'name' => 'Realtime Admin',
            'email' => 'rt.admin@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $admin->save();

        $vendor = (new User())->forceFill([
            'name' => 'Realtime Vendor',
            'email' => 'rt.vendor@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $vendor->save();

        // Guests must be rejected
        $this->post('/realtime/auth', [
            'channel_name' => "private-user.{$customer->id}",
            'socket_id' => '12345.67890',
        ])->assertRedirect('/login');

        // Own private user channel returns Pusher HMAC auth payload
        $ownAuth = $this->actingAs($customer)
            ->postJson('/realtime/auth', [
                'channel_name' => "private-user.{$customer->id}",
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(200)
            ->json();

        $this->assertArrayHasKey('auth', $ownAuth);
        $this->assertStringStartsWith('test_public_key_123:', (string) $ownAuth['auth']);

        // Other user's channel is forbidden
        $this->actingAs($customer)
            ->postJson('/realtime/auth', [
                'channel_name' => "private-user.{$admin->id}",
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(403);

        // Customer cannot subscribe to admin or vendor channels
        $this->actingAs($customer)
            ->postJson('/realtime/auth', [
                'channel_name' => 'private-role.admins',
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(403);

        // Matching roles succeed
        $this->actingAs($admin)
            ->postJson('/realtime/auth', [
                'channel_name' => 'private-role.admins',
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(200);

        $this->actingAs($vendor)
            ->postJson('/realtime/auth', [
                'channel_name' => 'private-role.vendors',
                'socket_id' => '12345.67890',
            ])
            ->assertStatus(200);
    }

    /** @test */
    public function creating_notification_triggers_pusher_only_when_configured(): void
    {
        $user = (new User())->forceFill([
            'name' => 'Notif Recipient',
            'email' => 'rt.notif@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $user->save();

        $captured = [];
        RealtimeBroadcastService::fakeUsing(function (array $channels, string $event, array $payload) use (&$captured) {
            $captured[] = compact('channels', 'event', 'payload');
        });

        // Under BROADCAST_DRIVER=log in phpunit.xml, no trigger fires
        Notification::create([
            'user_id' => $user->id,
            'type' => 'ORDER_PLACED',
            'severity' => 'info',
            'title' => 'Silent In Log Mode',
            'message' => 'Should stay silent.',
            'is_read' => false,
        ]);
        $this->assertCount(0, $captured);

        // When Pusher is enabled, notification creation pushes notification.created
        $this->configureFakePusherInTesting();

        $notif = Notification::create([
            'user_id' => $user->id,
            'type' => 'QUOTE_RECEIVED',
            'severity' => 'info',
            'title' => 'New Estimate Ready',
            'message' => 'Workshop posted an estimate.',
            'action_url' => '/requests',
            'is_read' => false,
        ]);

        $this->assertCount(1, $captured);
        $this->assertSame(["private-user.{$user->id}"], $captured[0]['channels']);
        $this->assertSame('notification.created', $captured[0]['event']);
        $this->assertSame((int) $notif->id, $captured[0]['payload']['id']);
        $this->assertSame('New Estimate Ready', $captured[0]['payload']['title']);
    }

    /** @test */
    public function authenticated_layout_renders_public_pusher_bootstrap_without_leaking_secret(): void
    {
        $customer = (new User())->forceFill([
            'name' => 'Layout Bootstrap Tester',
            'email' => 'rt.layout@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $customer->save();

        // Disabled under log driver
        $this->actingAs($customer)
            ->get('/notifications')
            ->assertStatus(200)
            ->assertDontSee('window.__MERAMOT_PUSHER__', false)
            ->assertDontSee('/js/realtime.js', false);

        // Enabled exposes public key & cluster ONLY (never secret)
        $this->configureFakePusherInTesting();

        $resp = $this->actingAs($customer)
            ->get('/notifications')
            ->assertStatus(200)
            ->assertSee('window.__MERAMOT_PUSHER__', false)
            ->assertSee('test_public_key_123', false)
            ->assertSee('/js/realtime.js', false)
            ->assertSee('js.pusher.com', false);

        $this->assertStringNotContainsString('super_secret_should_never_leak', $resp->getContent());
    }
}
