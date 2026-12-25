<?php

namespace Tests\Feature;

use App\Models\DeliveryAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MobileAndThemeStandardsTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, string $email): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill([
            'name' => ucfirst($role) . ' Mobile Tester',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());
    }

    /** @test */
    public function compiled_css_includes_ios_zoom_prevention_safe_area_and_dark_mode_safeguards(): void
    {
        $css = $this->get('/styles/compiled.css')->assertStatus(200)->getContent();

        $this->assertStringContainsString('env(safe-area-inset-bottom', $css);
        $this->assertStringContainsString('font-size:16px', str_replace(' ', '', $css));
        $this->assertStringContainsString('border-\\[\\#d9e5d5\\]', $css);
        $this->assertStringContainsString('--accent-foreground', $css);
    }

    /** @test */
    public function mobile_viewport_theme_sync_and_role_bottom_nav_render_cleanly(): void
    {
        // Guest sees compact header, theme-color sync, and 5-tab bottom bar
        $guestHome = $this->get('/')
            ->assertStatus(200)
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('id="meramot-theme-color"', false)
            ->assertSee('id="meramot-mobile-bottom-nav"', false);
        $this->assertStringContainsString('>Shops<', $guestHome->getContent());
        $this->assertStringContainsString('>Mistri AI<', $guestHome->getContent());

        // Distraction-free flows suppress the bottom tab bar
        $this->get('/ai-consultant/chat')
            ->assertStatus(200)
            ->assertSee('viewport-fit=cover', false)
            ->assertDontSee('id="meramot-mobile-bottom-nav"', false);

        $this->get('/login')
            ->assertStatus(200)
            ->assertDontSee('id="meramot-mobile-bottom-nav"', false);

        // Customer sees Requests tab
        $customer = $this->createUser('customer', 'mobile.cust@example.org');
        $custHtml = $this->actingAs($customer)
            ->get('/')
            ->assertStatus(200)
            ->assertSee('id="meramot-mobile-bottom-nav"', false)
            ->getContent();
        $this->assertStringContainsString('href="/requests"', $custHtml);

        // Admin sees Admin bottom tabs (Hub, Vendors, Ledger, Payouts, Menu)
        $admin = $this->createUser('admin', 'mobile.admin@example.org');
        $adminHtml = $this->actingAs($admin)
            ->get('/admin')
            ->assertStatus(200)
            ->assertSee('id="meramot-mobile-bottom-nav"', false)
            ->getContent();
        $this->assertStringContainsString('href="/admin/financial-overview"', $adminHtml);

        // Delivery Rider workspace renders unified layout bottom bar & theme toggle
        $rider = $this->createUser('delivery_agent', 'mobile.rider@example.org');
        DeliveryAgent::create([
            'user_id' => $rider->id,
            'applicant_name' => $rider->name,
            'applicant_phone' => '01700000999',
            'personal_email' => $rider->email,
            'company_email' => 'rider.mobile@meramot.demo',
            'nid_number' => '1999123456789',
            'vehicle_type' => 'MOTORCYCLE',
            'registration_status' => 'APPROVED',
            'status' => 'AVAILABLE',
            'is_active' => true,
        ]);
        $this->actingAs($rider)
            ->get('/delivery')
            ->assertStatus(200)
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('id="meramot-theme-color"', false)
            ->assertSee('id="meramot-mobile-bottom-nav"', false)
            ->assertSee('toggleDark()', false);
    }
}
