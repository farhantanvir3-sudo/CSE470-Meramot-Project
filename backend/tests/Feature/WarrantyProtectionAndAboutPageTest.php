<?php

namespace Tests\Feature;

use App\Models\IssuedWarranty;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\SparePartWarranty;
use App\Models\User;
use App\Models\VendorProfile;
use App\Models\WarrantyClaim;
use App\Services\WarrantyLifecycleService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WarrantyProtectionAndAboutPageTest extends TestCase
{
    use RefreshDatabase;

    private function createSellerWithShop(): array
    {
        $vendor = User::factory()->create([
            'role' => 'vendor',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_active' => true,
        ]);

        $profile = VendorProfile::create([
            'user_id' => $vendor->id,
            'owner_name' => $vendor->name,
            'business_email' => $vendor->email,
            'phone' => '01711002233',
            'shop_name' => 'Trusted Hardware Hub',
            'brand_name' => 'Trusted Hardware Hub',
            'verification_status' => 'approved',
            'warranty_agreement_accepted' => true,
            'warranty_agreement_accepted_at' => now(),
            'shop_address' => 'Road 11, Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'spare_parts' => true,
        ]);

        $shop = RepairShop::factory()->create([
            'vendor_profile_id' => $profile->id,
            'name' => 'Trusted Hardware Hub',
            'slug' => 'trusted-hardware-hub-' . uniqid(),
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Road 11, Banani, Dhaka',
            'categories' => ['SPARE_PARTS', 'IN_SHOP_REPAIR'],
            'supports_pickup' => false,
            'supports_onsite_repair' => true,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'is_active' => true,
            'is_public' => true,
        ]);

        return [$vendor, $profile, $shop];
    }

    public function test_vendor_warranty_remedies_require_at_least_one_and_render_selected_remedies_only(): void
    {
        [$vendor, , $shop] = $this->createSellerWithShop();

        // 1. Selecting a warranty window with ZERO remedies checked must fail validation
        $this->actingAs($vendor)->postJson('/vendor/spare-parts', [
            'shop_id' => $shop->id,
            'part_category' => 'Display & Touch',
            'brand' => 'Samsung',
            'title' => 'Galaxy A54 Super AMOLED Panel',
            'base_price' => 4500,
            'stock_quantity' => 10,
            'has_warranty' => '1',
            'warranty_days' => 90,
            'warranty_remedies_submitted' => '1',
        ])->assertStatus(422)->assertJsonValidationErrors(['warranty_remedies']);

        // 2. Selecting Replacement + Free Repair ONLY stores REPLACEMENT_OR_REPAIR and hides Refund
        $this->actingAs($vendor)->post('/vendor/spare-parts', [
            'shop_id' => $shop->id,
            'part_category' => 'Display & Touch',
            'brand' => 'Samsung',
            'title' => 'Galaxy A54 Super AMOLED Panel',
            'base_price' => 4500,
            'stock_quantity' => 10,
            'has_warranty' => '1',
            'warranty_days' => 90,
            'warranty_remedies_submitted' => '1',
            'covers_replacement' => '1',
            'covers_free_repair' => '1',
        ])->assertRedirect();

        $listing = SparePartListing::where('title', 'Galaxy A54 Super AMOLED Panel')->firstOrFail();
        $warranty = SparePartWarranty::where('spare_part_listing_id', $listing->id)->firstOrFail();

        $this->assertSame(SparePartWarranty::COVERAGE_REPLACEMENT_OR_REPAIR, $warranty->coverage_type);
        $this->assertTrue($warranty->covers_replacement);
        $this->assertTrue($warranty->covers_free_repair);
        $this->assertFalse($warranty->covers_refund);

        $this->get('/spare-parts/' . $listing->slug)
            ->assertOk()
            ->assertSee('data-listing-warranty-card', false)
            ->assertSee('90-Day Warranty')
            ->assertSee('✓ Replacement')
            ->assertSee('✓ Free Repair')
            ->assertDontSee('✓ Refund');
    }

    public function test_no_vendor_warranty_shows_yellow_7_day_platform_protection_and_issues_proof_backed_claim(): void
    {
        [, $profile, $shop] = $this->createSellerWithShop();
        $customer = User::factory()->create(['role' => 'customer', 'city' => 'Dhaka', 'area' => 'Banani', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        // Listing with NO vendor warranty (warranty_days = 0)
        $noWarrantyPart = SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => 'mechanic-uv50-no-warranty-' . uniqid(),
            'product_group_key' => 'pgk-uv50-test',
            'sku' => 'SKU-UV50-' . uniqid(),
            'title' => 'Mechanic UV50 Soldering Flux Syringe',
            'part_category' => 'Tools, Consumables & Soldering',
            'brand' => 'Mechanic',
            'base_price' => 450,
            'warranty_days' => 0,
            'stock_quantity' => 25,
            'is_active' => true,
        ]);

        // Detail page shows Yellow 7-Day Platform Buyer Protection card
        $this->get('/spare-parts/' . $noWarrantyPart->slug)
            ->assertOk()
            ->assertSee('data-listing-platform-warranty-card', false)
            ->assertSee('Meramot 7-Day Platform Buyer Protection')
            ->assertSee('No Vendor Warranty')
            ->assertDontSee('Meramot protection does not apply');

        // Completed spare-part order without vendor warranty auto-issues 7-day Platform Buyer Protection certificate
        $spReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'requested_shop_id' => $shop->id,
            'title' => $noWarrantyPart->title,
            'description' => 'Direct Spare Part Order',
            'problem' => 'Order soldering flux',
            'device_type' => 'Spare Part Order',
            'brand' => 'Mechanic',
            'model_name' => 'UV50',
            'mode' => 'DIRECT_REPAIR',
            'status' => RepairRequest::STATUS_COMPLETED,
            'preferred_pickup' => false,
            'preferred_service_type' => 'walk_in',
            'contact_phone' => '01711112222',
            'quoted_final_amount' => 500.00,
        ]);

        $spJob = RepairJob::create([
            'repair_request_id' => $spReq->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'completed_at' => now(),
            'has_warranty' => false,
            'warranty_days' => 0,
            'final_quoted_amount' => 450.00,
            'final_quote_items' => [[
                'id' => 'sp_' . $noWarrantyPart->id,
                'spare_part_id' => $noWarrantyPart->id,
                'title' => $noWarrantyPart->title,
                'price' => 450.00,
                'part_unit_price' => 450.00,
                'quantity' => 1,
                'source' => 'SPARE_PART',
                'has_warranty' => false,
                'warranty_days' => 0,
            ]],
        ]);

        $issuedSp = app(WarrantyLifecycleService::class)->issueOrderWarrantiesForCompletedJob($spJob);
        $this->assertCount(1, $issuedSp);
        $platformW = $issuedSp[0];
        $this->assertTrue($platformW->isPlatformProtection());
        $this->assertSame(7, (int) $platformW->duration_days);
        $this->assertNull($platformW->spare_part_warranty_id);

        // Completed repair service job with has_warranty = false ALSO auto-issues 7-day Platform Buyer Protection
        $svcReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'requested_shop_id' => $shop->id,
            'title' => 'Ultrasonic Port Cleaning Service',
            'description' => 'Port clean',
            'problem' => 'Dirty port',
            'device_type' => 'Smartphone',
            'brand' => 'Xiaomi',
            'model_name' => 'Redmi Note 12',
            'mode' => 'DIRECT_REPAIR',
            'status' => RepairRequest::STATUS_COMPLETED,
            'preferred_pickup' => false,
            'preferred_service_type' => 'walk_in',
            'contact_phone' => '01711112222',
            'quoted_final_amount' => 700.00,
        ]);
        $svcJob = RepairJob::create([
            'repair_request_id' => $svcReq->id,
            'shop_id' => $shop->id,
            'status' => 'COMPLETED',
            'completed_at' => now(),
            'has_warranty' => false,
            'warranty_days' => 0,
            'final_quoted_amount' => 650.00,
        ]);
        $issuedSvc = app(WarrantyLifecycleService::class)->issueOrderWarrantiesForCompletedJob($svcJob);
        $this->assertCount(1, $issuedSvc);
        $this->assertTrue($issuedSvc[0]->isPlatformProtection());
        $this->assertSame('REPAIR_SERVICE', $issuedSvc[0]->item_type);

        // Past Orders & Track page highlight 7-Day Platform Protection (amber)
        $this->actingAs($customer)->get('/requests?filter=COMPLETED')
            ->assertOk()
            ->assertSee('7-Day Platform Claim');
        $this->actingAs($customer)->get('/requests/' . $spReq->id . '/track')
            ->assertOk()
            ->assertSee('7-DAY PLATFORM PROTECTION')
            ->assertSee('data-warranty-tier="platform"', false);

        // Platform Buyer Protection claim REQUIRES at least 1 proof image
        $this->actingAs($customer)->postJson("/warranties/{$platformW->id}/claims", [
            'preferred_remedy' => 'REFUND',
            'explanation' => 'Received dried out syringe flux that cannot dispense or melt solder.',
        ])->assertStatus(422)->assertJsonValidationErrors(['evidence_images']);

        // Submitting with proof image succeeds and displays 7-Day Platform Protection badge in Admin Arbitration
        $photoBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $proofImg = UploadedFile::fake()->createWithContent('dried-flux.png', $photoBytes);

        $this->actingAs($customer)->postJson("/warranties/{$platformW->id}/claims", [
            'preferred_remedy' => 'REFUND',
            'explanation' => 'Received dried out syringe flux that cannot dispense or melt solder.',
            'evidence_images' => [$proofImg],
        ])->assertCreated();

        $claim = WarrantyClaim::where('issued_warranty_id', $platformW->id)->firstOrFail();
        $this->actingAs($admin)->get('/admin/warranties')
            ->assertOk()
            ->assertSee("Claim Ticket #{$claim->id}")
            ->assertSee('7-Day Platform Protection');
    }

    public function test_vendor_signup_requires_accepting_7_day_customer_protection_agreement(): void
    {
        Storage::fake('public');

        // /vendor/apply without accept_warranty_agreement fails validation
        $this->post('/vendor/apply', [
            'owner_name' => 'Rashedul Islam',
            'business_email' => 'rashed.unagreed@workshop.bd',
            'phone' => '01755667788',
            'shop_name' => 'Rashed Bench',
            'password' => 'VendorSecure123',
            'password_confirmation' => 'VendorSecure123',
            'shop_latitude' => 23.7940,
            'shop_longitude' => 90.4043,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'in_shop_repair' => '1',
        ])->assertSessionHasErrors(['accept_warranty_agreement']);

        $this->assertDatabaseMissing('vendor_profiles', [
            'business_email' => 'rashed.unagreed@workshop.bd',
        ]);

        // /vendor/apply WITH accept_warranty_agreement succeeds and records acceptance
        $this->post('/vendor/apply', [
            'owner_name' => 'Rashedul Islam',
            'business_email' => 'rashed.agreed@workshop.bd',
            'phone' => '01755667788',
            'shop_name' => 'Rashed Bench',
            'password' => 'VendorSecure123',
            'password_confirmation' => 'VendorSecure123',
            'shop_latitude' => 23.7940,
            'shop_longitude' => 90.4043,
            'city' => 'Dhaka',
            'area' => 'Banani',
            'in_shop_repair' => '1',
            'accept_warranty_agreement' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $profile = VendorProfile::where('business_email', 'rashed.agreed@workshop.bd')->firstOrFail();
        $this->assertTrue((bool) $profile->warranty_agreement_accepted);
        $this->assertNotNull($profile->warranty_agreement_accepted_at);

        // /vendor/onboarding also requires acceptance
        $this->post('/vendor/onboarding', [
            'owner_name' => 'Nadia Hasan',
            'owner_email' => 'nadia.unagreed@workshop.bd',
            'owner_phone' => '01711998877',
            'owner_password' => 'VendorSecure123',
            'shop_name' => 'Nadia Lab',
            'business_license_no' => 'TRAD/DNCC/991122',
            'nid_number' => '1993112233445',
            'gps_address' => 'Banani, Dhaka',
            'same_as_gps_location' => '1',
            'categories' => ['Laptop'],
        ])->assertSessionHasErrors(['accept_warranty_agreement']);
    }

    public function test_about_page_explains_service_fee_and_warranty_tiers_and_is_linked_in_footer(): void
    {
        $this->assertFileExists(public_path('images/about/workbench-blueprint.svg'));
        $this->assertFileExists(public_path('images/about/knolling-calibration.svg'));
        $this->assertFileExists(public_path('images/about/custody-seal-dossier.svg'));

        $this->get('/about')
            ->assertOk()
            ->assertSee('Trusted Intermediary')
            ->assertSee('Why Meramot Charges a Service Fee')
            ->assertSee('Vendor-Verified Extended Warranty')
            ->assertSee('7-Day Platform Buyer Protection')
            ->assertSee('/images/about/workbench-blueprint.svg', false)
            ->assertSee('/images/about/knolling-calibration.svg', false)
            ->assertSee('/images/about/custody-seal-dossier.svg', false)
            ->assertSee('/images/spare-parts/clean/laptop-motherboard.webp', false);

        $this->get('/')
            ->assertOk()
            ->assertSee('href="' . route('about') . '"', false)
            ->assertSee('About Us');
    }

    public function test_seeder_diversifies_vendor_warranty_remedies_and_includes_platform_protected_items(): void
    {
        $this->seed(DatabaseSeeder::class);

        $hasPlatformItems = SparePartListing::where('warranty_days', 0)->exists();
        $this->assertTrue($hasPlatformItems);

        $distinctCoverageTypes = SparePartWarranty::query()->distinct()->pluck('coverage_type')->all();
        $this->assertGreaterThan(2, count($distinctCoverageTypes));
    }
}
