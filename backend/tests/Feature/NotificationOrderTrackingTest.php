<?php

namespace Tests\Feature;

use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Notification;
use App\Models\NotificationMute;
use App\Models\Order;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\Tracking;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NotificationOrderTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function createVerifiedVendor(string $shopName, string $email, bool $wholesalerOnly = false): array
    {
        $user = User::factory()->create([
            'role' => 'vendor',
            'email' => $email,
            'name' => $shopName . ' Owner',
            'phone' => '+8801711' . random_int(100000, 999999),
            'is_active' => true,
        ]);

        $profile = VendorProfile::create([
            'user_id' => $user->id,
            'owner_name' => $user->name,
            'business_email' => $email,
            'phone' => $user->phone,
            'shop_name' => $shopName,
            'brand_name' => $shopName,
            'business_license_no' => 'TRAD-' . random_int(10000, 99999),
            'nid_number' => '19901234' . random_int(10000, 99999),
            'shop_address' => 'Banani Road 11, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'verification_status' => 'approved',
            'categories' => $wholesalerOnly ? ['SPARE_PARTS'] : ['Laptop', 'Mobile Phone'],
            'specialties' => $wholesalerOnly ? ['Spare Parts'] : ['Laptop', 'Mobile Phone'],
            'courier_pickup' => true,
            'in_shop_repair' => !$wholesalerOnly,
            'spare_parts' => true,
        ]);

        $shop = RepairShop::factory()->create([
            'vendor_profile_id' => $profile->id,
            'name' => $shopName,
            'slug' => \Illuminate\Support\Str::slug($shopName) . '-' . $profile->id,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'supports_pickup' => true,
            'supports_onsite_repair' => !$wholesalerOnly,
            'categories' => $wholesalerOnly ? ['SPARE_PARTS'] : ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
        ]);

        return [$user, $profile, $shop];
    }

    /** @test */
    public function guest_home_renders_clean_notification_panel_without_cheesy_fillers()
    {
        $res = $this->get('/');
        $res->assertStatus(200);
        $res->assertSee('meramotNotificationPanel', false);
        $res->assertSee('No notifications', false);
        $res->assertDontSee('Live Estimates &amp; Diagnostics Active', false);
        $res->assertDontSee('Live Estimates & Diagnostics Active', false);
        $res->assertDontSee('Nationwide Workshop Network', false);
        $res->assertDontSee('Notifications &amp; Alerts', false);
    }

    /** @test */
    public function customer_receives_order_tracking_and_non_muteable_ban_notifications()
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        [$vendorUser, , $shop] = $this->createVerifiedVendor('Banani Tech Repair', 'vendor1@meramot.test');
        $customer = User::factory()->create([
            'role' => 'customer',
            'phone' => '+8801712345678',
            'address' => 'House 8, Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
        ]);

        // 1. Customer creates a repair request -> Order, Tracking, and Customer `orders` notification created
        $this->actingAs($customer)->post('/requests', [
            'device_type' => 'Laptop',
            'brand' => 'Apple',
            'model_name' => 'MacBook Pro 14',
            'issue_title' => 'Display backlight dim',
            'issue_description' => 'Backlight dims after 5 minutes of use.',
            'preferred_service_type' => 'pickup_dropoff',
            'contact_phone' => '01712345678',
            'pickup_address' => 'House 8, Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'preferred_shop_id' => $shop->id,
        ])->assertRedirect();

        $req = RepairRequest::latest('id')->firstOrFail();
        $order = Order::where('repair_request_id', $req->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals($customer->id, $order->buyer_user_id);
        $this->assertEquals('REPAIR_REQUEST', $order->order_type);
        $this->assertFalse($order->is_b2b_vendor_order);

        $this->assertTrue(
            Tracking::where('order_id', $order->id)->where('stage', 'ORDER_PLACED')->exists()
        );
        $this->assertTrue(
            Notification::where('user_id', $customer->id)->where('source_key', 'orders')->exists()
        );

        // 2. Vendor submits bid -> notifies customer (`orders`) with shop entity metadata
        $this->actingAs($vendorUser)->post("/vendor/requests/{$req->id}/bid", [
            'shop_id' => $shop->id,
            'parts_cost' => 1500,
            'labor_cost' => 500,
            'estimated_days' => 2,
        ])->assertRedirect();

        $bidNotif = Notification::where('user_id', $customer->id)
            ->where('type', 'BID_SUBMITTED')
            ->latest('id')
            ->first();
        $this->assertNotNull($bidNotif);
        $this->assertEquals('orders', $bidNotif->source_key);
        $this->assertEquals('shop', $bidNotif->source_entity_type);
        $this->assertEquals($shop->id, $bidNotif->source_entity_id);

        // 3. Ban notice uses non-muteable `account_moderation` source_key
        $this->actingAs($admin)->post("/admin/users/{$customer->id}/ban", [
            'reason' => 'Abusive language in review',
        ])->assertRedirect();

        $this->assertTrue(
            Notification::where('user_id', $customer->id)
                ->where('source_key', 'account_moderation')
                ->where('severity', 'danger')
                ->exists()
        );

        $this->actingAs($customer)->postJson('/notifications/mute', [
            'source_key' => 'account_moderation',
            'source_label' => 'Account Notice',
        ])->assertStatus(422);
    }

    /** @test */
    public function vendor_receives_b2b_incoming_and_bulk_purchase_tracking_notifications()
    {
        [$supplierVendor, $supplierProfile, $supplierShop] = $this->createVerifiedVendor(
            'Elephant Road Wholesale Parts',
            'supplier@meramot.test',
            true
        );
        [$buyerVendor, $buyerProfile, $buyerShop] = $this->createVerifiedVendor(
            'Gulshan Repair Lab',
            'buyer.vendor@meramot.test',
            false
        );

        $part = SparePartListing::create([
            'shop_id' => $supplierShop->id,
            'vendor_profile_id' => $supplierProfile->id,
            'title' => 'iPhone 15 OLED Display Assembly',
            'slug' => 'iphone-15-oled-assembly',
            'product_group_key' => 'iphone-15-oled-assembly',
            'part_category' => 'Displays & Touchscreens',
            'brand' => 'Apple',
            'compatible_model' => 'iPhone 15',
            'base_price' => 4500,
            'stock_quantity' => 50,
            'wholesale_enabled' => true,
            'wholesale_min_qty' => 5,
            'wholesale_base_discount_pct' => 15,
            'is_active' => true,
        ]);

        // 1. Buyer vendor adds wholesale parts from supplier vendor shop & checks out
        $this->actingAs($buyerVendor)->post('/cart/add', [
            'spare_part_id' => $part->id,
            'quantity' => 5,
        ])->assertRedirect();

        $this->actingAs($buyerVendor)->post('/cart/checkout/place', [
            'shop_id' => $supplierShop->id,
            'fulfillment_mode' => 'COURIER_PICKUP',
            'schedule_type' => 'NOW',
            'delivery_type' => 'REGULAR',
            'payment_method' => 'CASH',
            'area' => 'Banani',
            'address' => 'Road 12, Banani, Dhaka',
            'phone' => '01711998877',
        ])->assertRedirect();

        $req = RepairRequest::latest('id')->firstOrFail();
        $order = Order::where('repair_request_id', $req->id)->first();
        $this->assertNotNull($order);
        $this->assertTrue($order->is_b2b_vendor_order);
        $this->assertEquals(Order::TYPE_VENDOR_BULK_PARTS, $order->order_type);
        $this->assertEquals($buyerVendor->id, $order->buyer_user_id);
        $this->assertEquals($supplierVendor->id, $order->seller_vendor_user_id);

        // Supplier vendor sees `vendor_b2b_incoming`
        $this->assertTrue(
            Notification::where('user_id', $supplierVendor->id)
                ->where('source_key', 'vendor_b2b_incoming')
                ->exists()
        );

        // Buyer vendor sees `vendor_bulk_purchases`
        $this->assertTrue(
            Notification::where('user_id', $buyerVendor->id)
                ->where('source_key', 'vendor_bulk_purchases')
                ->exists()
        );

        // 2. Supplier vendor accepts direct B2B order -> buyer vendor gets bulk purchase update + Tracking milestone
        $this->actingAs($supplierVendor)->post("/vendor/direct-orders/{$req->id}/respond", [
            'decision' => 'accept',
        ])->assertRedirect();

        $this->assertTrue(
            Tracking::where('order_id', $order->id)->where('stage', 'ASSIGNED')->exists()
        );
        $this->assertGreaterThanOrEqual(
            2,
            Notification::where('user_id', $buyerVendor->id)
                ->where('source_key', 'vendor_bulk_purchases')
                ->count()
        );

        // 3. Supplier updates job status to RETURN_SCHEDULED -> buyer vendor notified on bulk purchase
        $job = RepairJob::where('repair_request_id', $req->id)->firstOrFail();
        $this->actingAs($supplierVendor)->post("/vendor/jobs/{$job->id}/status", [
            'status' => 'RETURN_SCHEDULED',
        ])->assertRedirect();

        $this->assertTrue(
            Tracking::where('order_id', $order->id)->where('stage', 'RETURN_SCHEDULED')->exists()
        );
        $this->assertGreaterThanOrEqual(
            3,
            Notification::where('user_id', $buyerVendor->id)
                ->where('source_key', 'vendor_bulk_purchases')
                ->count()
        );
    }

    /** @test */
    public function admin_is_notified_for_new_signups_vendor_applications_and_ledger_changes()
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        // 1. New customer signup -> `user_signups`
        $this->post('/register', [
            'name' => 'Tanvir Ahmed',
            'email' => 'tanvir.new@meramot.test',
            'phone' => '01755667788',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect();

        $this->assertTrue(
            Notification::where('user_id', $admin->id)
                ->where('source_key', 'user_signups')
                ->where('type', 'USER_SIGNUP')
                ->exists()
        );

        auth()->logout();

        // 2. New vendor application -> `vendor_applications`
        $this->post('/vendor/apply', [
            'owner_name' => 'Karim Workshop Owner',
            'business_email' => 'karim.shop@meramot.test',
            'phone' => '01799887766',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'shop_name' => 'Karim Precision Lab',
            'business_license_no' => 'TRAD-99881',
            'nid_number' => '1992123456789',
            'city' => 'Dhaka',
            'area' => 'Mirpur',
            'shop_address' => 'Section 10, Mirpur, Dhaka',
            'gps_address' => 'Mirpur 10, Dhaka',
            'shop_latitude' => 23.8069,
            'shop_longitude' => 90.3687,
            'specialties' => ['Laptop'],
            'courier_pickup' => '1',
            'in_shop_repair' => '1',
            'accept_warranty_agreement' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue(
            Notification::where('user_id', $admin->id)
                ->where('source_key', 'vendor_applications')
                ->exists()
        );

        // 3. Direct ledger entry -> `ledger_changes`
        FinancialLedger::create([
            'entry_type' => 'ADJUSTMENT',
            'direction' => 'CREDIT',
            'amount' => 1250.00,
            'currency' => 'BDT',
            'description' => 'Audit reconciliation adjustment',
            'effective_at' => now(),
        ]);

        $this->assertTrue(
            Notification::where('user_id', $admin->id)
                ->where('source_key', 'ledger_changes')
                ->exists()
        );

        // 4. Role feed contains Admin sources only
        $feed = $this->actingAs($admin)->getJson('/notifications/feed')->assertStatus(200)->json();
        $sourceKeys = array_column($feed['sources'], 'key');
        $this->assertContains('user_signups', $sourceKeys);
        $this->assertContains('vendor_applications', $sourceKeys);
        $this->assertContains('ledger_changes', $sourceKeys);
    }

    /** @test */
    public function user_can_mute_unmute_sources_toggle_read_dismiss_and_clear_all_notifications()
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $n1 = Notification::create([
            'user_id' => $customer->id,
            'type' => 'BID_SUBMITTED',
            'source_key' => 'orders',
            'source_label' => 'Orders & Quotes',
            'title' => 'New Estimate Received',
            'message' => 'Workshop sent an estimate.',
            'action_url' => '/requests/1/track',
            'is_read' => false,
        ]);

        $n2 = Notification::create([
            'user_id' => $customer->id,
            'type' => 'delivery_milestone',
            'source_key' => 'tracking',
            'source_label' => 'Tracking Updates',
            'title' => 'Courier Dispatched',
            'message' => 'Rider is heading to pickup address.',
            'action_url' => '/requests/1/track',
            'is_read' => false,
        ]);

        // 1. Feed shows 2 unread
        $this->actingAs($customer)->getJson('/notifications/feed')
            ->assertStatus(200)
            ->assertJson([
                'authenticated' => true,
                'unread_count' => 2,
                'total_count' => 2,
            ]);

        // 2. Mute `tracking` -> feed excludes `tracking`, unread becomes 1
        $muteRes = $this->actingAs($customer)->postJson('/notifications/mute', [
            'source_key' => 'tracking',
            'source_label' => 'Tracking Updates',
        ])->assertStatus(200);
        $this->assertEquals(1, $muteRes->json('unread_count'));
        $this->assertCount(1, $muteRes->json('feed.items'));
        $this->assertEquals($n1->id, $muteRes->json('feed.items.0.id'));

        // 3. Toggle read on n1
        $toggleRes = $this->actingAs($customer)->postJson("/notifications/{$n1->id}/toggle-read")
            ->assertStatus(200);
        $this->assertTrue($toggleRes->json('is_read'));
        $this->assertEquals(0, $toggleRes->json('unread_count'));

        // 4. Unmute `tracking` -> unread becomes 1 again
        $unmuteRes = $this->actingAs($customer)->postJson('/notifications/unmute', [
            'source_key' => 'tracking',
        ])->assertStatus(200);
        $this->assertEquals(1, $unmuteRes->json('unread_count'));

        // 5. Dismiss n2 -> only n1 remains
        $dismissRes = $this->actingAs($customer)->postJson("/notifications/{$n2->id}/dismiss")
            ->assertStatus(200);
        $this->assertCount(1, $dismissRes->json('feed.items'));

        // 6. Clear all -> 0 items & 0 unread; `/notifications` shows clean empty message
        $clearRes = $this->actingAs($customer)->postJson('/notifications/clear')
            ->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'unread_count' => 0,
            ]);
        $this->assertCount(0, $clearRes->json('feed.items'));

        $center = $this->actingAs($customer)->get('/notifications')->assertStatus(200);
        $center->assertSee('No new notifications', false);
    }
}
