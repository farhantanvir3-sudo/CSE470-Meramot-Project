<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FinancialLedger;
use App\Models\RepairShop;
use App\Models\User;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminColumnFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill([
            'name' => 'Admin Filter Tester',
            'email' => 'admin.filters@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());
    }

    private function extractServerTableBodyHtml(string $html): string
    {
        $matched = preg_match('/<table[^>]*data-server-filter-table="true"[^>]*>.*?<tbody[^>]*>(.*?)<\/tbody>/s', $html, $m);
        $this->assertSame(1, $matched, 'Expected server-filterable table body in response.');
        return (string) ($m[1] ?? '');
    }

    /** @test */
    public function admin_verify_vendors_supports_multi_column_server_filters_and_sorting(): void
    {
        $admin = $this->createAdmin();

        $u1 = (new User())->forceFill([
            'name' => 'Vendor Alpha',
            'email' => 'alpha@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $u1->save();
        $vp1 = VendorProfile::create([
            'user_id' => $u1->id,
            'owner_name' => 'Owner Alpha',
            'business_email' => $u1->email,
            'phone' => '01711111111',
            'shop_name' => 'Alpha Dhaka Pro Fix',
            'brand_name' => 'Alpha Dhaka Pro Fix',
            'business_license_no' => 'LIC-ALPHA-101',
            'nid_number' => '1111111111',
            'verification_status' => 'approved',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_branched' => true,
            'sms_lead_subscription_expires_at' => now()->addDays(20),
            'sms_lead_plan_code' => 'SMS_LEAD_PRO_MONTHLY',
        ]);
        RepairShop::create([
            'vendor_profile_id' => $vp1->id,
            'name' => 'Alpha Dhaka Branch 1',
            'slug' => 'alpha-dhaka-1',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_active' => true,
            'is_public' => true,
            'is_featured' => true,
        ]);
        RepairShop::create([
            'vendor_profile_id' => $vp1->id,
            'name' => 'Alpha Dhaka Branch 2',
            'slug' => 'alpha-dhaka-2',
            'city' => 'Dhaka',
            'area' => 'Gulshan',
            'is_active' => true,
            'is_public' => true,
            'is_featured' => false,
        ]);

        $u2 = (new User())->forceFill([
            'name' => 'Vendor Beta',
            'email' => 'beta@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $u2->save();
        $vp2 = VendorProfile::create([
            'user_id' => $u2->id,
            'owner_name' => 'Owner Beta',
            'business_email' => $u2->email,
            'phone' => '01822222222',
            'shop_name' => 'Beta Chattogram Care',
            'brand_name' => 'Beta Chattogram Care',
            'business_license_no' => 'LIC-BETA-202',
            'nid_number' => '2222222222',
            'verification_status' => 'approved',
            'city' => 'Chattogram',
            'area' => 'Agrabad',
            'is_branched' => false,
            'sms_lead_subscription_expires_at' => null,
        ]);
        RepairShop::create([
            'vendor_profile_id' => $vp2->id,
            'name' => 'Beta Chattogram Shop',
            'slug' => 'beta-ctg-1',
            'city' => 'Chattogram',
            'area' => 'Agrabad',
            'is_active' => true,
            'is_public' => true,
            'is_featured' => false,
        ]);

        // Unfiltered page has server filter table attributes + both vendors
        $this->actingAs($admin)
            ->get('/admin/vendors/pending')
            ->assertStatus(200)
            ->assertSee('data-server-filter-table="true"', false)
            ->assertSee('__meramotAdminColFiltersInit', false)
            ->assertSee('Alpha Dhaka Pro Fix')
            ->assertSee('Beta Chattogram Care');

        // Filter by cities[]=dhaka & sms_pro[]=pro
        $this->actingAs($admin)
            ->get('/admin/vendors/pending?cities[]=dhaka&sms_pro[]=pro')
            ->assertStatus(200)
            ->assertSee('Alpha Dhaka Pro Fix')
            ->assertDontSee('Beta Chattogram Care');

        // Filter by branch_tier[]=single & featured[]=standard
        $this->actingAs($admin)
            ->get('/admin/vendors/pending?branch_tier[]=single&featured[]=standard')
            ->assertStatus(200)
            ->assertSee('Beta Chattogram Care')
            ->assertDontSee('Alpha Dhaka Pro Fix');

        // Column-only search on col_license + sort
        $this->actingAs($admin)
            ->get('/admin/vendors/pending?col_license=BETA-202&sort_col=brand&sort_dir=asc')
            ->assertStatus(200)
            ->assertSee('Beta Chattogram Care')
            ->assertDontSee('Alpha Dhaka Pro Fix');

        // Column-only search on col_brand
        $this->actingAs($admin)
            ->get('/admin/vendors/pending?col_brand=Alpha')
            ->assertStatus(200)
            ->assertSee('Alpha Dhaka Pro Fix')
            ->assertDontSee('Beta Chattogram Care');
    }

    /** @test */
    public function admin_financial_overview_supports_multi_column_server_filters(): void
    {
        $admin = $this->createAdmin();

        $e1 = FinancialLedger::create([
            'entry_type' => 'CUSTOMER_PAYMENT',
            'direction' => 'CREDIT',
            'amount' => 1500,
            'description' => 'Alpha screen payment settled',
        ]);
        $e2 = FinancialLedger::create([
            'entry_type' => 'REFUND',
            'direction' => 'DEBIT',
            'amount' => 400,
            'description' => 'Beta warranty refund issued',
        ]);

        $resp = $this->actingAs($admin)
            ->get('/admin/financial-overview?entry_types[]=REFUND&directions[]=DEBIT&col_description=Beta')
            ->assertStatus(200);
        $tbody = $this->extractServerTableBodyHtml($resp->getContent());
        $this->assertStringContainsString('Beta warranty refund issued', $tbody);
        $this->assertStringNotContainsString('Alpha screen payment settled', $tbody);

        $resp2 = $this->actingAs($admin)
            ->get('/admin/financial-overview?col_entry_id=' . $e1->id)
            ->assertStatus(200);
        $tbody2 = $this->extractServerTableBodyHtml($resp2->getContent());
        $this->assertStringContainsString('Alpha screen payment settled', $tbody2);
        $this->assertStringNotContainsString('Beta warranty refund issued', $tbody2);
    }

    /** @test */
    public function admin_payouts_and_audit_logs_support_server_column_filters_and_all_admin_pages_load(): void
    {
        $admin = $this->createAdmin();

        $vendorUser = (new User())->forceFill([
            'name' => 'Payout Vendor',
            'email' => 'payout.vendor@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'vendor',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $vendorUser->save();
        $vp = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => 'Payout Owner',
            'business_email' => $vendorUser->email,
            'phone' => '01733333333',
            'shop_name' => 'Gamma Electronics',
            'brand_name' => 'Gamma Electronics',
            'business_license_no' => 'LIC-GAMMA-1',
            'nid_number' => '3333333333',
            'verification_status' => 'approved',
        ]);
        $shop = RepairShop::create([
            'vendor_profile_id' => $vp->id,
            'name' => 'Gamma Electronics',
            'slug' => 'gamma-electronics',
            'city' => 'Dhaka',
            'area' => 'Mirpur',
            'is_active' => true,
            'is_public' => true,
        ]);

        VendorPayout::create([
            'shop_id' => $shop->id,
            'reference_code' => 'PYT-GAMMA-100',
            'payout_method' => 'BKASH',
            'payout_account' => '01733333333',
            'amount' => 1200,
            'gross_reference_amount' => 1300,
            'commission_deducted' => 100,
            'status' => 'PENDING',
        ]);
        VendorPayout::create([
            'shop_id' => $shop->id,
            'reference_code' => 'PYT-DELTA-200',
            'payout_method' => 'NAGAD',
            'payout_account' => '01844444444',
            'amount' => 900,
            'gross_reference_amount' => 1000,
            'commission_deducted' => 100,
            'status' => 'PAID',
        ]);

        $this->actingAs($admin)
            ->get('/admin/payouts/manage?statuses[]=PENDING&channels[]=BKASH&recipient_types[]=VENDOR&col_reference=GAMMA')
            ->assertStatus(200)
            ->assertSee('PYT-GAMMA-100')
            ->assertDontSee('PYT-DELTA-200');

        AuditLog::create([
            'actor_id' => $admin->id,
            'action' => 'vendor_sms_pro_granted',
            'target_resource' => 'vendor_profiles:99',
            'ip_address' => '10.10.10.1',
        ]);
        AuditLog::create([
            'actor_id' => $admin->id,
            'action' => 'dispute_resolved',
            'target_resource' => 'dispute_cases:55',
            'ip_address' => '192.168.1.50',
        ]);

        $auditResp = $this->actingAs($admin)
            ->get('/admin/audit-logs?actions[]=vendor_sms_pro_granted&col_resource=vendor_profiles&col_ip=10.10.10.1')
            ->assertStatus(200);
        $auditTbody = $this->extractServerTableBodyHtml($auditResp->getContent());
        $this->assertStringContainsString('vendor_sms_pro_granted', $auditTbody);
        $this->assertStringNotContainsString('dispute_resolved', $auditTbody);

        foreach ([
            '/admin',
            '/admin/vendors/pending',
            '/admin/delivery-agents/pending',
            '/admin/financial-overview',
            '/admin/payouts/manage',
            '/admin/moderation',
            '/admin/warranties',
            '/admin/vouchers',
            '/admin/audit-logs',
        ] as $adminRoute) {
            $this->actingAs($admin)
                ->get($adminRoute)
                ->assertStatus(200)
                ->assertSee('__meramotAdminColFiltersInit', false);
        }
    }

    /** @test */
    public function zero_refresh_live_nav_asset_and_regions_render_across_pages(): void
    {
        $jsResp = $this->get('/js/live-nav.js')->assertStatus(200);
        $this->assertStringContainsString('MeramotLiveNav', $jsResp->getContent());

        $admin = $this->createAdmin();

        $adminRegions = [
            '/admin/vendors/pending' => 'admin-vendors-directory',
            '/admin/financial-overview' => 'admin-ledger-journal',
            '/admin/payouts/manage' => 'admin-payouts-table',
            '/admin/audit-logs' => 'admin-audit-logs',
            '/admin/warranties' => 'admin-warranties-claims',
            '/admin/moderation' => 'admin-moderation-audit',
        ];

        foreach ($adminRegions as $route => $regionId) {
            $this->actingAs($admin)
                ->get($route)
                ->assertStatus(200)
                ->assertSee('/js/live-nav.js', false)
                ->assertSee('data-live-region="' . $regionId . '"', false);
        }

        $publicRegions = [
            '/spare-parts' => 'spare-parts-catalog',
            '/packages/catalog' => 'packages-catalog',
            '/shops' => 'shops-explore',
        ];

        foreach ($publicRegions as $route => $regionId) {
            $this->get($route)
                ->assertStatus(200)
                ->assertSee('/js/live-nav.js', false)
                ->assertSee('data-live-region="' . $regionId . '"', false);
        }

        $customer = (new User())->forceFill([
            'name' => 'Customer LiveNav Tester',
            'email' => 'customer.livenav@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
        $customer->save();

        foreach ([
            '/notifications' => 'notifications-center',
            '/requests' => 'customer-requests-list',
        ] as $route => $regionId) {
            $this->actingAs($customer)
                ->get($route)
                ->assertStatus(200)
                ->assertSee('/js/live-nav.js', false)
                ->assertSee('data-live-region="' . $regionId . '"', false);
        }
    }
}
