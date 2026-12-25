<?php

namespace Tests\Feature;

use App\Http\Controllers\AuditLogController;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuditLogMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, string $email): User
    {
        return tap(new User(), fn (User $u) => $u->forceFill([
            'name' => ucfirst($role) . ' Tester',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());
    }

    /** @test */
    public function audit_log_model_enforces_append_only_immutability(): void
    {
        $admin = $this->createUser('admin', 'admin.immutable@example.org');

        $entry = AuditLogController::logEvent(
            $admin->id,
            'disburse_payout',
            'vendor_payouts:10',
            ['status' => 'PENDING'],
            ['status' => 'PAID', 'amount' => 2500],
            '10.20.30.40'
        );

        $this->assertNotNull($entry);
        $this->assertSame('disburse_payout', $entry->action);
        $this->assertSame('10.20.30.40', $entry->ip_address);

        $updated = $entry->update(['action' => 'tampered_action', 'ip_address' => '0.0.0.0']);
        $deleted = $entry->delete();

        $this->assertFalse($updated);
        $this->assertFalse($deleted);

        $fresh = AuditLog::findOrFail($entry->id);
        $this->assertSame('disburse_payout', $fresh->action);
        $this->assertSame('10.20.30.40', $fresh->ip_address);
        $this->assertSame(['status' => 'PAID', 'amount' => 2500], $fresh->payload_after);
    }

    /** @test */
    public function security_events_are_recorded_on_failed_logins_admin_logins_and_unauthorized_admin_access(): void
    {
        $customer = $this->createUser('customer', 'cust.sec@example.org');
        $admin = $this->createUser('admin', 'admin.sec@example.org');

        // 1. Non-admin hits /admin/audit-logs -> 403 + unauthorized_admin_access logged
        $this->actingAs($customer)
            ->get('/admin/audit-logs')
            ->assertStatus(403);

        $this->assertTrue(
            AuditLog::where('actor_id', $customer->id)
                ->where('action', 'unauthorized_admin_access')
                ->where('target_resource', '/admin/audit-logs')
                ->exists()
        );

        // 2. Failed login attempt logs login_failed
        $this->post('/login', [
            'identifier' => $customer->email,
            'password' => 'WrongPass999!',
        ])->assertStatus(302);

        $this->assertTrue(
            AuditLog::where('actor_id', $customer->id)
                ->where('action', 'login_failed')
                ->exists()
        );

        // 3. Admin login succeeds and logs admin_login_success
        $this->post('/login', [
            'identifier' => $admin->email,
            'password' => 'Password123!',
        ])->assertStatus(302);

        $this->assertTrue(
            AuditLog::where('actor_id', $admin->id)
                ->where('action', 'admin_login_success')
                ->exists()
        );
    }

    /** @test */
    public function admin_audit_monitor_supports_category_flagged_filters_state_diffs_and_csv_export(): void
    {
        $admin = $this->createUser('admin', 'admin.monitor@example.org');

        AuditLogController::logEvent(
            $admin->id,
            'vendor_approved',
            'vendor_profiles:12',
            ['verification_status' => 'pending'],
            ['verification_status' => 'approved'],
            '192.168.10.5'
        );

        AuditLogController::logEvent(
            $admin->id,
            'disburse_payout',
            'vendor_payouts:88',
            ['status' => 'PENDING'],
            ['status' => 'PAID', 'amount' => 4500],
            '192.168.10.6'
        );

        AuditLogController::logEvent(
            null,
            'login_failed',
            'auth:intruder@example.org',
            null,
            ['identifier' => 'intruder@example.org', 'reason' => 'invalid_credentials'],
            '203.0.113.77'
        );

        // Default view shows KPI summary and state-diff values
        $this->actingAs($admin)
            ->get('/admin/audit-logs')
            ->assertStatus(200)
            ->assertSee('Platform Audit Logging')
            ->assertSee('vendor_approved')
            ->assertSee('disburse_payout')
            ->assertSee('login_failed')
            ->assertSee('verification_status:')
            ->assertDontSee('Upcoming Release Expansion');

        // Flagged filter narrows to high-risk security events
        $flaggedResp = $this->actingAs($admin)
            ->get('/admin/audit-logs?flagged=1')
            ->assertStatus(200);
        preg_match('/<tbody[^>]*>(.*?)<\/tbody>/s', $flaggedResp->getContent(), $m);
        $tbody = (string) ($m[1] ?? '');
        $this->assertStringContainsString('login_failed', $tbody);
        $this->assertStringNotContainsString('vendor_approved', $tbody);

        // Category=PAYOUT narrows to payout/settlement events
        $payoutResp = $this->actingAs($admin)
            ->get('/admin/audit-logs?category=PAYOUT')
            ->assertStatus(200);
        preg_match('/<tbody[^>]*>(.*?)<\/tbody>/s', $payoutResp->getContent(), $m2);
        $payoutTbody = (string) ($m2[1] ?? '');
        $this->assertStringContainsString('disburse_payout', $payoutTbody);
        $this->assertStringNotContainsString('vendor_approved', $payoutTbody);

        // CSV Export downloads compliance trail and logs audit_export_csv
        $exportResp = $this->actingAs($admin)
            ->get('/admin/audit-logs/export?category=SECURITY')
            ->assertStatus(200);

        $this->assertStringContainsString('text/csv', (string) $exportResp->headers->get('Content-Type'));
        $csv = $exportResp->streamedContent();
        $this->assertStringContainsString('Timestamp,Category,Severity,Action', $csv);
        $this->assertStringContainsString('login_failed', $csv);

        $this->assertTrue(
            AuditLog::where('actor_id', $admin->id)
                ->where('action', 'audit_export_csv')
                ->exists()
        );
    }

    /** @test */
    public function csv_export_neutralizes_formula_injection_and_blocks_non_admins(): void
    {
        $customer = $this->createUser('customer', 'cust.export@example.org');
        $admin = $this->createUser('admin', 'admin.export@example.org');

        $this->actingAs($customer)
            ->get('/admin/audit-logs/export')
            ->assertStatus(403);

        $this->assertTrue(
            AuditLog::where('actor_id', $customer->id)
                ->where('action', 'unauthorized_admin_access')
                ->where('target_resource', '/admin/audit-logs/export')
                ->exists()
        );

        AuditLogController::logEvent(
            $admin->id,
            'vendor_approved',
            '=HYPERLINK("http://evil.test","click")',
            ['note' => '+cmd'],
            ['note' => '=SUM(A1:A2)'],
            '198.51.100.12'
        );

        $exportResp = $this->actingAs($admin)
            ->get('/admin/audit-logs/export?col_ip=198.51.100.12')
            ->assertStatus(200);

        $csv = $exportResp->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK(\"\"http://evil.test\"\",\"\"click\"\")", $csv);
    }
}
