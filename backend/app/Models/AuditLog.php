<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * ============================================================================
 * Feature R20: System Audit Logging & Security Compliance Monitor
 * ============================================================================
 * Assigned Developer: Md. Nawshad Zaman Khan [23301622]
 * Immutable systemwide audit trail recording administrative approvals,
 * payout disbursements, moderation sanctions, and security events.
 * ============================================================================
 */
class AuditLog extends Model
{
    use HasFactory;

    public const CATEGORY_APPROVAL = 'APPROVAL';
    public const CATEGORY_PAYOUT = 'PAYOUT';
    public const CATEGORY_MODERATION = 'MODERATION';
    public const CATEGORY_SECURITY = 'SECURITY';
    public const CATEGORY_SYSTEM = 'SYSTEM';

    public const HIGH_RISK_ACTIONS = [
        'login_failed',
        'unauthorized_admin_access',
        'privilege_escalation',
        'password_reset_completed',
        'user_banned',
        'moderation_user_suspend',
        'review_deleted_and_user_banned',
        'shop_delisted',
        'vendor_rejected',
        'rider_rejected',
        'payout_request_cancelled',
        'admin_manual_refund',
        'dispute_opened',
        'override_milestone',
    ];

    protected $fillable = [
        'actor_id',
        'action', // e.g., 'vendor_approved', 'disburse_payout', 'user_banned', 'login_failed'
        'target_resource',
        'payload_before',
        'payload_after',
        'ip_address',
    ];

    protected $casts = [
        'payload_before' => 'array',
        'payload_after' => 'array',
    ];

    /**
     * Enforce strict append-only immutability on audit trail records.
     */
    protected static function boot()
    {
        parent::boot();

        static::updating(function () {
            return false;
        });

        static::deleting(function () {
            return false;
        });
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Append a new immutable audit event safely without interrupting caller flows.
     */
    public static function record(
        ?int $actorId,
        string $action,
        string $targetResource = 'platform',
        ?array $payloadBefore = null,
        ?array $payloadAfter = null,
        ?string $ipAddress = null
    ): ?self {
        try {
            $resolvedActorId = $actorId ?? auth()->id();
            $resolvedIp = $ipAddress ?? (app()->runningInConsole() ? '127.0.0.1' : (request()->ip() ?? '127.0.0.1'));

            return self::create([
                'actor_id' => $resolvedActorId,
                'action' => trim($action) !== '' ? trim($action) : 'SYSTEM_EVENT',
                'target_resource' => trim($targetResource) !== '' ? trim($targetResource) : 'platform',
                'payload_before' => $payloadBefore,
                'payload_after' => $payloadAfter,
                'ip_address' => $resolvedIp,
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Classify an action into one of the core governance/compliance domains.
     */
    public static function classifyCategory(?string $action): string
    {
        $a = strtolower(trim((string) $action));
        if ($a === '') {
            return self::CATEGORY_SYSTEM;
        }

        if (
            str_contains($a, 'login')
            || str_contains($a, 'logout')
            || str_contains($a, 'password')
            || str_contains($a, 'unauthorized')
            || str_contains($a, 'privilege')
            || str_contains($a, 'security')
            || str_contains($a, 'audit_export')
        ) {
            return self::CATEGORY_SECURITY;
        }

        if (
            str_contains($a, 'payout')
            || str_contains($a, 'disburse')
            || str_contains($a, 'settle')
            || str_contains($a, 'commission')
            || str_contains($a, 'refund')
            || str_contains($a, 'payment')
            || str_contains($a, 'ledger')
        ) {
            return self::CATEGORY_PAYOUT;
        }

        if (
            str_contains($a, 'ban')
            || str_contains($a, 'moderation')
            || str_contains($a, 'review')
            || str_contains($a, 'dispute')
            || str_contains($a, 'delist')
            || str_contains($a, 'restore_shop')
            || str_contains($a, 'suspend')
            || str_contains($a, 'warn')
        ) {
            return self::CATEGORY_MODERATION;
        }

        if (
            str_contains($a, 'approve')
            || str_contains($a, 'reject')
            || str_contains($a, 'vendor_')
            || str_contains($a, 'rider_')
            || str_contains($a, 'voucher')
            || str_contains($a, 'sms_pro')
            || str_contains($a, 'status')
        ) {
            return self::CATEGORY_APPROVAL;
        }

        return self::CATEGORY_SYSTEM;
    }

    public function category(): string
    {
        return self::classifyCategory($this->action);
    }

    public function isSuspicious(): bool
    {
        $a = strtolower(trim((string) $this->action));
        if (in_array($a, self::HIGH_RISK_ACTIONS, true)) {
            return true;
        }

        return str_contains($a, 'failed')
            || str_contains($a, 'unauthorized')
            || str_contains($a, 'privilege')
            || str_contains($a, 'ban')
            || str_contains($a, 'suspend')
            || str_contains($a, 'delist');
    }

    public function severity(): string
    {
        $a = strtolower(trim((string) $this->action));
        if (
            str_contains($a, 'unauthorized')
            || str_contains($a, 'privilege')
            || str_contains($a, 'login_failed')
            || str_contains($a, 'ban')
            || str_contains($a, 'suspend')
            || str_contains($a, 'delist')
        ) {
            return 'HIGH';
        }

        if (
            $this->isSuspicious()
            || $this->category() === self::CATEGORY_PAYOUT
            || str_contains($a, 'reject')
            || str_contains($a, 'password')
        ) {
            return 'MEDIUM';
        }

        return 'LOW';
    }

    /**
     * Compute field-level state changes between payload_before and payload_after.
     */
    public function changedFieldsDiff(): array
    {
        $before = is_array($this->payload_before) ? $this->payload_before : [];
        $after = is_array($this->payload_after) ? $this->payload_after : [];
        $keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
        $diffs = [];

        foreach ($keys as $key) {
            $oldVal = $before[$key] ?? null;
            $newVal = $after[$key] ?? null;
            if ($oldVal !== $newVal) {
                $diffs[] = [
                    'field' => (string) $key,
                    'before' => $this->formatDiffValue($oldVal),
                    'after' => $this->formatDiffValue($newVal),
                ];
            }
        }

        return $diffs;
    }

    private function formatDiffValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        }

        return (string) $value;
    }

    public function scopeSecurityFlagged($query)
    {
        return $query->where(function ($q) {
            $q->whereIn('action', self::HIGH_RISK_ACTIONS)
                ->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", ['%failed%'])
                ->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", ['%unauthorized%'])
                ->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", ['%privilege%'])
                ->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", ['%ban%'])
                ->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", ['%suspend%'])
                ->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", ['%delist%']);
        });
    }
}
