<?php

namespace Tests\Feature;

use App\Models\NotificationLog;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Services\MultiChannelNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class VendorSmsSubscriptionAndMatchingTest extends TestCase
{
    use RefreshDatabase;

    private function createVendorFixture(array $overrides = []): array
    {
        static $counter = 1;
        $idx = $counter++;

        $user = (new User())->forceFill([
            'name' => $overrides['owner_name'] ?? "Vendor User {$idx}",
            'email' => $overrides['email'] ?? "vendor{$idx}@example.org",
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'phone' => $overrides['phone'] ?? ('017120000' . str_pad((string) $idx, 2, '0', STR_PAD_LEFT)),
            'is_email_verified' => true,
            'is_phone_verified' => $overrides['is_phone_verified'] ?? true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $user->save();

        $profile = VendorProfile::create([
            'user_id' => $user->id,
            'owner_name' => $user->name,
            'business_email' => $user->email,
            'phone' => $user->phone,
            'alert_phone' => $user->phone,
            'shop_name' => $overrides['shop_name'] ?? "Test Shop {$idx}",
            'brand_name' => $overrides['shop_name'] ?? "Test Shop {$idx}",
            'business_license_no' => "TRAD-{$idx}",
            'nid_number' => "199000000{$idx}",
            'verification_status' => 'approved',
            'city' => $overrides['city'] ?? 'Dhaka',
            'area' => $overrides['area'] ?? 'Banani',
            'categories' => $overrides['categories'] ?? ['Mobile Phone'],
            'specialties' => $overrides['specialties'] ?? ['Mobile Phone Repair'],
            'courier_pickup' => $overrides['courier_pickup'] ?? true,
            'in_shop_repair' => $overrides['in_shop_repair'] ?? true,
            'spare_parts' => $overrides['spare_parts'] ?? false,
            'rating' => $overrides['rating'] ?? 4.7,
            'notify_sms_enabled' => $overrides['notify_sms_enabled'] ?? false,
            'notify_email_enabled' => true,
            'notify_in_app_enabled' => true,
            'notify_new_requests' => true,
            'sms_lead_subscription_expires_at' => $overrides['sms_expires_at'] ?? null,
            'sms_lead_plan_code' => !empty($overrides['sms_expires_at'])
                ? VendorSubscriptionRequest::PLAN_SMS_LEAD_PRO_MONTHLY
                : null,
        ]);

        $shop = RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => $profile->shop_name,
            'slug' => "test-shop-{$idx}-" . uniqid(),
            'city' => $profile->city,
            'area' => $profile->area,
            'address' => "{$profile->area}, {$profile->city}",
            'phone' => $user->phone,
            'email' => $user->email,
            'categories' => $profile->categories,
            'specialties' => $profile->specialties,
            'supports_pickup' => $profile->courier_pickup,
            'supports_onsite_repair' => $profile->in_shop_repair,
            'rating' => $profile->rating,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
        ]);

        return [$user, $profile, $shop];
    }

    /** @test */
    public function relevant_vendor_matching_filters_irrelevant_shops_and_gates_sms_to_pro_subscribers(): void
    {
        $customer = (new User())->forceFill([
            'name' => 'Customer One',
            'email' => 'customer1@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'phone' => '01812000111',
            'is_email_verified' => true,
        ]);
        $customer->save();

        // 1. Relevant Dhaka Phone + Pro Subscriber -> In-App + Email + SMS
        [$proUser, $proProfile, $proShop] = $this->createVendorFixture([
            'shop_name' => 'Dhaka iPhone Pro Lab',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Mobile Phone / iPhone'],
            'specialties' => ['Smartphone Screen Replacement'],
            'phone' => '01712345601',
            'notify_sms_enabled' => true,
            'sms_expires_at' => now()->addDays(30),
        ]);

        // 2. Relevant Dhaka Phone + Free Plan -> In-App + Email only (NO SMS)
        [$freeUser, $freeProfile, $freeShop] = $this->createVendorFixture([
            'shop_name' => 'Dhaka Phone Free Shop',
            'city' => 'Dhaka',
            'area' => 'Gulshan',
            'categories' => ['Mobile Phone'],
            'specialties' => ['Phone Battery & Display'],
            'phone' => '01712345602',
            'notify_sms_enabled' => false,
            'sms_expires_at' => null,
        ]);

        // 3. Irrelevant Dhaka Laptop-Only Shop (even with Pro) -> Excluded completely
        [$laptopUser] = $this->createVendorFixture([
            'shop_name' => 'Dhaka MacBook & Laptop Experts',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Laptop'],
            'specialties' => ['Laptop Motherboard'],
            'phone' => '01712345603',
            'notify_sms_enabled' => true,
            'sms_expires_at' => now()->addDays(30),
        ]);

        // 4. Irrelevant Chattogram Phone Shop (even with Pro) -> Excluded completely
        [$ctgUser] = $this->createVendorFixture([
            'shop_name' => 'Chattogram Phone Fixers',
            'city' => 'Chattogram',
            'area' => 'Agrabad',
            'categories' => ['Mobile Phone'],
            'specialties' => ['Phone Repair'],
            'phone' => '01712345604',
            'notify_sms_enabled' => true,
            'sms_expires_at' => now()->addDays(30),
        ]);

        // 5. Irrelevant Dhaka Pure Spare-Parts Wholesaler -> Excluded completely
        [$partsUser] = $this->createVendorFixture([
            'shop_name' => 'Dhaka Parts Wholesale Hub',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'categories' => ['Mobile Phone'],
            'specialties' => ['Mobile Phone Parts'],
            'courier_pickup' => false,
            'in_shop_repair' => false,
            'spare_parts' => true,
            'phone' => '01712345605',
            'notify_sms_enabled' => true,
            'sms_expires_at' => now()->addDays(30),
        ]);

        $req = RepairRequest::create([
            'customer_id' => $customer->id,
            'title' => 'iPhone 15 Pro cracked display',
            'description' => 'Needs OLED screen replacement',
            'device_type' => 'Mobile Phone',
            'brand' => 'Apple',
            'model_name' => 'iPhone 15 Pro',
            'issue_category' => 'Display',
            'pickup_method' => 'COURIER',
            'return_method' => 'COURIER',
            'pickup_address' => 'Road 11, Banani, Dhaka',
            'status' => RepairRequest::STATUS_BIDDING,
        ]);

        $notifier = app(MultiChannelNotificationService::class);
        $dispatchedCount = $notifier->notifyVendorsOfNewRequest($req, 5);

        $this->assertSame(2, $dispatchedCount);

        // Matched shops got In-App + Email
        $this->assertTrue(UserNotification::where('user_id', $proUser->id)->where('type', 'NEW_REPAIR_REQUEST')->exists());
        $this->assertTrue(UserNotification::where('user_id', $freeUser->id)->where('type', 'NEW_REPAIR_REQUEST')->exists());

        // Excluded shops got zero alerts
        $this->assertFalse(UserNotification::where('user_id', $laptopUser->id)->exists());
        $this->assertFalse(UserNotification::where('user_id', $ctgUser->id)->exists());
        $this->assertFalse(UserNotification::where('user_id', $partsUser->id)->exists());

        // Only Pro relevant vendor received SMS
        $this->assertSame(1, NotificationLog::where('channel', 'SMS')->where('recipient', '8801712345601')->count());
        $this->assertSame(0, NotificationLog::where('channel', 'SMS')->where('recipient', '8801712345602')->count());
        $this->assertSame(0, NotificationLog::where('channel', 'SMS')->where('recipient', '8801712345603')->count());
        $this->assertSame(0, NotificationLog::where('channel', 'SMS')->where('recipient', '8801712345604')->count());
        $this->assertSame(0, NotificationLog::where('channel', 'SMS')->where('recipient', '8801712345605')->count());

        // Direct shop request notifies only the targeted shop
        $directReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $freeShop->id,
            'title' => 'Direct booking to Free Shop',
            'description' => 'Battery replacement',
            'device_type' => 'Mobile Phone',
            'pickup_address' => 'Gulshan, Dhaka',
            'status' => RepairRequest::STATUS_PENDING,
        ]);
        $directMatched = $notifier->findRelevantVendorsForRequest($directReq, 5);
        $this->assertCount(1, $directMatched);
        $this->assertSame($freeProfile->id, $directMatched->first()['vendor']->id);
    }

    /** @test */
    public function vendor_bkash_trx_submission_admin_approval_rejection_and_manual_toggle_work(): void
    {
        $admin = (new User())->forceFill([
            'name' => 'Meramot Admin',
            'email' => 'admin@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $admin->save();

        [$vendorUser, $vendorProfile] = $this->createVendorFixture([
            'shop_name' => 'Free Tier Workshop',
            'notify_sms_enabled' => false,
            'sms_expires_at' => null,
        ]);

        // Verify local bKash logo asset exists and renders on /vendor/alert-settings
        $this->assertFileExists(public_path('images/bkash-logo.svg'));

        // Admin hub & Verify Vendors expose SMS Pro Subscriptions desk even when 0 pending
        $this->actingAs($admin)
            ->get('/admin')
            ->assertStatus(200)
            ->assertSee('/admin/vendors/pending#sms-pro-subscriptions', false)
            ->assertSee('SMS Pro (0)');

        $this->actingAs($admin)
            ->get('/admin/vendors/pending')
            ->assertStatus(200)
            ->assertSee('id="sms-pro-subscriptions"', false)
            ->assertSee('/images/bkash-logo.svg', false);

        // Free vendor cannot force-enable SMS via settings POST
        $this->actingAs($vendorUser)
            ->get('/vendor/alert-settings')
            ->assertStatus(200)
            ->assertSee('01903514278')
            ->assertSee('/images/bkash-logo.svg', false);

        $this->actingAs($vendorUser)
            ->post('/vendor/alert-settings', [
                'alert_phone' => '01712345678',
                'notify_sms_enabled' => '1',
                'notify_email_enabled' => '1',
                'notify_in_app_enabled' => '1',
                'notify_new_requests' => '1',
            ])
            ->assertRedirect(route('vendor.alert-settings'));

        $this->assertFalse((bool) $vendorProfile->fresh()->notify_sms_enabled);

        // Vendor submits bKash TrxID
        $this->actingAs($vendorUser)
            ->post('/vendor/alert-settings/subscribe', [
                'sender_phone' => '01712345678',
                'transaction_id' => 'bk9x72lm4q',
            ])
            ->assertRedirect(route('vendor.alert-settings'))
            ->assertSessionHas('success');

        $sub = VendorSubscriptionRequest::where('vendor_profile_id', $vendorProfile->id)->first();
        $this->assertNotNull($sub);
        $this->assertSame('PENDING', $sub->status);
        $this->assertSame('01903514278', $sub->merchant_number);
        $this->assertSame('BK9X72LM4Q', $sub->transaction_id);

        // Admin views pending TrxID queue and approves
        $this->actingAs($admin)
            ->get('/admin/vendors/pending')
            ->assertStatus(200)
            ->assertSee('BK9X72LM4Q');

        $this->actingAs($admin)
            ->post("/admin/vendor-subscriptions/{$sub->id}/approve")
            ->assertRedirect();

        $vendorProfile->refresh();
        $this->assertTrue($vendorProfile->hasActiveSmsLeadSubscription());
        $this->assertTrue((bool) $vendorProfile->notify_sms_enabled);
        $this->assertSame('APPROVED', $sub->fresh()->status);

        // Admin manual Revoke + Grant demo toggle
        $this->actingAs($admin)
            ->post("/admin/vendors/{$vendorProfile->id}/sms-pro-toggle", ['action' => 'revoke'])
            ->assertRedirect();

        $vendorProfile->refresh();
        $this->assertFalse($vendorProfile->hasActiveSmsLeadSubscription());
        $this->assertFalse((bool) $vendorProfile->notify_sms_enabled);

        // Duplicate TrxID from earlier approved request cannot be reused
        $this->actingAs($vendorUser)
            ->post('/vendor/alert-settings/subscribe', [
                'sender_phone' => '01712345678',
                'transaction_id' => 'BK9X72LM4Q',
            ])
            ->assertSessionHasErrors('transaction_id');

        // Second submission rejected by Admin
        $this->actingAs($vendorUser)
            ->post('/vendor/alert-settings/subscribe', [
                'sender_phone' => '01712345678',
                'transaction_id' => 'NEWTRX9988',
            ])
            ->assertRedirect(route('vendor.alert-settings'));

        $secondSub = VendorSubscriptionRequest::where('transaction_id', 'NEWTRX9988')->firstOrFail();
        $this->actingAs($admin)
            ->post("/admin/vendor-subscriptions/{$secondSub->id}/reject", [
                'admin_note' => 'TrxID not matched in statement',
            ])
            ->assertRedirect();

        $this->assertSame('REJECTED', $secondSub->fresh()->status);
        $this->assertFalse($vendorProfile->fresh()->hasActiveSmsLeadSubscription());

        // Admin 1-click Grant Pro (30d)
        $this->actingAs($admin)
            ->post("/admin/vendors/{$vendorProfile->id}/sms-pro-toggle", ['action' => 'grant'])
            ->assertRedirect();

        $this->assertTrue($vendorProfile->fresh()->hasActiveSmsLeadSubscription());
        $this->assertTrue((bool) $vendorProfile->fresh()->notify_sms_enabled);

        // History table continues displaying reviewed TrxIDs on /admin/vendors/pending
        $this->actingAs($admin)
            ->get('/admin/vendors/pending')
            ->assertStatus(200)
            ->assertSee('Recent Subscription Applications')
            ->assertSee('BK9X72LM4Q')
            ->assertSee('NEWTRX9988');
    }

    /** @test */
    public function vendor_dashboard_exposes_inline_phone_verification_and_verifies_otp(): void
    {
        [$vendorUser, $vendorProfile] = $this->createVendorFixture([
            'phone' => '',
            'is_phone_verified' => false,
        ]);
        $vendorUser->forceFill(['phone' => null, 'is_phone_verified' => false])->save();
        $vendorProfile->update(['phone' => null, 'alert_phone' => null]);

        $this->actingAs($vendorUser)
            ->get('/vendor/dashboard')
            ->assertStatus(200)
            ->assertSee('Verify Phone Number');

        $this->actingAs($vendorUser)
            ->postJson('/api/verification/send-otp', [
                'channel' => 'phone',
                'phone' => '01798765432',
            ])
            ->assertStatus(200)
            ->assertJsonPath('phone', '01798765432');

        $vendorUser->refresh();
        $this->assertNotNull($vendorUser->phone_otp_code);
        $this->assertSame('01798765432', $vendorUser->phone);

        $this->actingAs($vendorUser)
            ->postJson('/api/verification/verify-otp', [
                'channel' => 'phone',
                'otp' => $vendorUser->phone_otp_code,
            ])
            ->assertStatus(200);

        $this->assertTrue((bool) $vendorUser->fresh()->is_phone_verified);
        $this->assertSame('01798765432', $vendorProfile->fresh()->alert_phone);
    }
}
