<?php

namespace App\Services;

use App\Models\FinancialLedger;
use App\Models\Notification;
use App\Models\NotificationMute;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Role-aware In-App Notification Hub, Source Mute Manager, and Feed Serializer.
 */
class NotificationHubService
{
    public static bool $suppressAutoLedgerHook = false;

    /**
     * Execute a callback while suppressing single-row FinancialLedger created hooks,
     * useful for atomic multi-row settlements that emit a consolidated admin alert.
     */
    public static function withoutAutoLedgerNotifications(callable $callback)
    {
        $prev = self::$suppressAutoLedgerHook;
        self::$suppressAutoLedgerHook = true;
        try {
            return $callback();
        } finally {
            self::$suppressAutoLedgerHook = $prev;
        }
    }

    /**
     * Role-specific notification source catalog.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sourcesForRole(?string $role): array
    {
        $norm = strtolower(trim((string) $role));
        if ($norm === 'delivery') {
            $norm = 'delivery_agent';
        }

        return match ($norm) {
            'vendor' => [
                [
                    'key' => 'incoming_orders',
                    'label' => 'Incoming Orders',
                    'icon' => 'fa-inbox',
                    'can_mute' => true,
                ],
                [
                    'key' => 'job_tracking',
                    'label' => 'Job & Courier Tracking',
                    'icon' => 'fa-route',
                    'can_mute' => true,
                ],
                [
                    'key' => 'vendor_b2b_incoming',
                    'label' => 'Vendor Orders Received',
                    'icon' => 'fa-boxes-stacked',
                    'can_mute' => true,
                ],
                [
                    'key' => 'vendor_bulk_purchases',
                    'label' => 'Bulk Parts Purchases',
                    'icon' => 'fa-cart-flatbed',
                    'can_mute' => true,
                ],
                [
                    'key' => 'payouts_ledger',
                    'label' => 'Payouts & Settlements',
                    'icon' => 'fa-wallet',
                    'can_mute' => true,
                ],
                [
                    'key' => 'account_moderation',
                    'label' => 'Account Notice',
                    'icon' => 'fa-circle-exclamation',
                    'can_mute' => false,
                ],
            ],
            'admin' => [
                [
                    'key' => 'user_signups',
                    'label' => 'New Signups & Users',
                    'icon' => 'fa-user-plus',
                    'can_mute' => true,
                ],
                [
                    'key' => 'vendor_applications',
                    'label' => 'Vendor Applications',
                    'icon' => 'fa-store',
                    'can_mute' => true,
                ],
                [
                    'key' => 'ledger_changes',
                    'label' => 'Ledger Changes',
                    'icon' => 'fa-scale-balanced',
                    'can_mute' => true,
                ],
                [
                    'key' => 'moderation_disputes',
                    'label' => 'Moderation & Disputes',
                    'icon' => 'fa-shield-halved',
                    'can_mute' => true,
                ],
            ],
            'delivery_agent' => [
                [
                    'key' => 'delivery_jobs',
                    'label' => 'Delivery Jobs',
                    'icon' => 'fa-motorcycle',
                    'can_mute' => true,
                ],
                [
                    'key' => 'tracking',
                    'label' => 'Route Updates',
                    'icon' => 'fa-route',
                    'can_mute' => true,
                ],
                [
                    'key' => 'payouts_ledger',
                    'label' => 'Rider Payouts',
                    'icon' => 'fa-wallet',
                    'can_mute' => true,
                ],
                [
                    'key' => 'account_moderation',
                    'label' => 'Account Notice',
                    'icon' => 'fa-circle-exclamation',
                    'can_mute' => false,
                ],
            ],
            default => [
                [
                    'key' => 'orders',
                    'label' => 'Orders & Quotes',
                    'icon' => 'fa-bag-shopping',
                    'can_mute' => true,
                ],
                [
                    'key' => 'tracking',
                    'label' => 'Tracking Updates',
                    'icon' => 'fa-route',
                    'can_mute' => true,
                ],
                [
                    'key' => 'warranties',
                    'label' => 'Warranties',
                    'icon' => 'fa-shield-halved',
                    'can_mute' => true,
                ],
                [
                    'key' => 'account_moderation',
                    'label' => 'Account Notice',
                    'icon' => 'fa-circle-exclamation',
                    'can_mute' => false,
                ],
            ],
        };
    }

    /**
     * Resolve canonical `[source_key, source_label]` from an event type + user role.
     *
     * @return array{0: string, 1: string}
     */
    public static function inferSourceMetadata(string $type, ?string $role = null): array
    {
        $upper = strtoupper(trim($type));
        $normRole = strtolower(trim((string) $role));
        if ($normRole === 'delivery') {
            $normRole = 'delivery_agent';
        }

        if (
            in_array($upper, ['ACCOUNT_BANNED', 'ACCOUNT_UNBANNED', 'REVIEW_REMOVED', 'SHOP_DELISTED', 'SHOP_RESTORED'], true)
            || str_starts_with($upper, 'MODERATION_')
        ) {
            return $normRole === 'admin'
                ? ['moderation_disputes', 'Moderation & Disputes']
                : ['account_moderation', 'Account Notice'];
        }

        if (str_contains($upper, 'B2B_ORDER') || str_contains($upper, 'VENDOR_B2B')) {
            return ['vendor_b2b_incoming', 'Vendor Orders Received'];
        }

        if (str_contains($upper, 'BULK_PARTS') || str_contains($upper, 'VENDOR_BULK')) {
            return ['vendor_bulk_purchases', 'Bulk Parts Purchases'];
        }

        if (in_array($upper, ['USER_SIGNUP', 'RIDER_APPLICATION'], true)) {
            return ['user_signups', 'New Signups & Users'];
        }

        if (in_array($upper, ['VENDOR_APPLICATION', 'VENDOR_ONBOARDING'], true)) {
            return ['vendor_applications', 'Vendor Applications'];
        }

        if (in_array($upper, ['LEDGER_ENTRY', 'LEDGER_SETTLEMENT', 'COMMISSION_UPDATED', 'REFUND_ISSUED'], true)) {
            return $normRole === 'admin'
                ? ['ledger_changes', 'Ledger Changes']
                : ['payouts_ledger', 'Payouts & Settlements'];
        }

        if (str_contains($upper, 'PAYOUT') || str_contains($upper, 'SETTLEMENT')) {
            return $normRole === 'admin'
                ? ['ledger_changes', 'Ledger Changes']
                : ['payouts_ledger', $normRole === 'delivery_agent' ? 'Rider Payouts' : 'Payouts & Settlements'];
        }

        if (str_contains($upper, 'DELIVERY') || str_contains($upper, 'TRACKING')) {
            if ($normRole === 'vendor') {
                return ['job_tracking', 'Job & Courier Tracking'];
            }
            if ($normRole === 'delivery_agent') {
                return ['tracking', 'Route Updates'];
            }
            return ['tracking', 'Tracking Updates'];
        }

        if (str_contains($upper, 'WARRANTY')) {
            return ['warranties', 'Warranties'];
        }

        if ($normRole === 'vendor') {
            return ['incoming_orders', 'Incoming Orders'];
        }

        if ($normRole === 'admin') {
            if (str_contains($upper, 'DISPUTE') || str_contains($upper, 'BAN') || str_contains($upper, 'MODERATION')) {
                return ['moderation_disputes', 'Moderation & Disputes'];
            }
            return ['ledger_changes', 'Ledger Changes'];
        }

        if ($normRole === 'delivery_agent') {
            return ['delivery_jobs', 'Delivery Jobs'];
        }

        return ['orders', 'Orders & Quotes'];
    }

    public static function iconForSource(?string $sourceKey, string $severity = 'info'): string
    {
        if ($severity === 'danger') {
            return 'fa-ban';
        }

        return match ((string) $sourceKey) {
            'orders', 'incoming_orders' => 'fa-bag-shopping',
            'tracking', 'job_tracking' => 'fa-route',
            'vendor_b2b_incoming' => 'fa-boxes-stacked',
            'vendor_bulk_purchases' => 'fa-cart-flatbed',
            'payouts_ledger' => 'fa-wallet',
            'warranties' => 'fa-shield-halved',
            'user_signups' => 'fa-user-plus',
            'vendor_applications' => 'fa-store',
            'ledger_changes' => 'fa-scale-balanced',
            'moderation_disputes' => 'fa-shield-halved',
            'delivery_jobs' => 'fa-motorcycle',
            'account_moderation' => 'fa-circle-exclamation',
            default => 'fa-bell',
        };
    }

    /**
     * Check whether a given user has actively muted a notification source or entity.
     */
    public static function isMutedForUser(?User $user, ?string $sourceKey, ?string $entityKey = null): bool
    {
        if (!$user || !Schema::hasTable('notification_mutes')) {
            return false;
        }
        if ($sourceKey === 'account_moderation') {
            return false;
        }

        $candidates = array_values(array_filter([$sourceKey, $entityKey]));
        if (empty($candidates)) {
            return false;
        }

        return NotificationMute::where('user_id', $user->id)
            ->active()
            ->whereIn('source_key', $candidates)
            ->exists();
    }

    /**
     * Persist a notification row safely with source metadata and mute awareness.
     */
    public function notify(User $user, array $payload): ?Notification
    {
        if (!Schema::hasTable('user_notifications')) {
            return null;
        }

        $type = (string) ($payload['type'] ?? 'GENERAL');
        [$defaultKey, $defaultLabel] = self::inferSourceMetadata($type, $user->role);

        $sourceKey = (string) ($payload['source_key'] ?? $defaultKey);
        $sourceLabel = (string) ($payload['source_label'] ?? $defaultLabel);
        $entityType = $payload['source_entity_type'] ?? null;
        $entityId = $payload['source_entity_id'] ?? null;
        $entityKey = ($entityType && $entityId) ? "{$entityType}:{$entityId}" : null;

        $isMuted = self::isMutedForUser($user, $sourceKey, $entityKey);

        $data = [
            'user_id' => $user->id,
            'type' => $type,
            'severity' => (string) ($payload['severity'] ?? 'info'),
            'title' => mb_substr((string) ($payload['title'] ?? 'Notification'), 0, 180),
            'message' => mb_substr((string) ($payload['message'] ?? ''), 0, 900),
            'action_url' => $payload['action_url'] ?? null,
            'is_read' => false,
            'popup_shown_at' => $isMuted ? now() : ($payload['popup_shown_at'] ?? null),
        ];

        if (Schema::hasColumn('user_notifications', 'source_key')) {
            $data['source_key'] = $sourceKey;
            $data['source_label'] = $sourceLabel;
            $data['source_entity_type'] = $entityType;
            $data['source_entity_id'] = $entityId;
            $data['order_id'] = $payload['order_id'] ?? null;
            $data['tracking_id'] = $payload['tracking_id'] ?? null;
            $data['meta'] = $payload['meta'] ?? null;
        }

        return Notification::create($data);
    }

    /**
     * Broadcast an in-app notification to all active platform administrators.
     * Deliberately skips EMAIL logs so existing transactional email tests stay deterministic.
     */
    public function notifyAdmins(
        string $sourceKey,
        string $type,
        string $title,
        string $message,
        ?string $actionUrl = '/admin',
        string $severity = 'info',
        array $meta = []
    ): int {
        if (!Schema::hasTable('user_notifications')) {
            return 0;
        }

        $admins = User::where('role', 'admin')
            ->where('is_active', true)
            ->get(['id', 'role']);

        if ($admins->isEmpty()) {
            return 0;
        }

        [, $defaultLabel] = self::inferSourceMetadata($type, 'admin');
        $count = 0;

        foreach ($admins as $admin) {
            $this->notify($admin, [
                'type' => $type,
                'source_key' => $sourceKey,
                'source_label' => $defaultLabel,
                'severity' => $severity,
                'title' => $title,
                'message' => $message,
                'action_url' => $actionUrl,
                'meta' => $meta,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Notify platform admins when an individual FinancialLedger row is recorded.
     */
    public static function notifyAdminsLedgerEntry(FinancialLedger $entry): void
    {
        if (!Schema::hasTable('user_notifications') || !Schema::hasTable('users')) {
            return;
        }

        $typeLabels = FinancialLedger::ENTRY_TYPES;
        $label = $typeLabels[$entry->entry_type] ?? str_replace('_', ' ', ucfirst(strtolower((string) $entry->entry_type)));
        $amountFormatted = number_format((float) $entry->amount, 2);
        $severity = $entry->entry_type === 'REFUND' ? 'warning' : 'info';

        app(self::class)->notifyAdmins(
            sourceKey: 'ledger_changes',
            type: 'LEDGER_ENTRY',
            title: "Ledger {$entry->direction}: {$label}",
            message: "BDT {$amountFormatted} recorded" . ($entry->description ? " — {$entry->description}" : '.'),
            actionUrl: '/admin/financial-overview',
            severity: $severity,
            meta: [
                'ledger_id' => $entry->id,
                'entry_type' => $entry->entry_type,
                'direction' => $entry->direction,
                'amount' => (float) $entry->amount,
                'shop_id' => $entry->shop_id,
            ]
        );
    }

    /**
     * Serialize the live notification feed, role sources, and mute settings for the UI panel.
     *
     * @return array<string, mixed>
     */
    public function buildFeedPayload(?User $user, string $filter = 'all', int $limit = 15): array
    {
        if (!$user || !Schema::hasTable('user_notifications')) {
            return [
                'authenticated' => false,
                'role' => 'guest',
                'unread_count' => 0,
                'total_count' => 0,
                'has_unseen_popup' => false,
                'items' => [],
                'sources' => [],
                'entity_mutes' => [],
            ];
        }

        $roleSources = self::sourcesForRole($user->role);
        $activeMutes = Schema::hasTable('notification_mutes')
            ? NotificationMute::where('user_id', $user->id)->active()->get()
            : collect();

        $mutedKeySet = $activeMutes->pluck('source_key')->flip()->all();
        $entityMutes = $activeMutes
            ->filter(fn (NotificationMute $m) => str_contains($m->source_key, ':'))
            ->map(fn (NotificationMute $m) => [
                'source_key' => $m->source_key,
                'source_label' => $m->source_label,
            ])
            ->values()
            ->all();

        $sources = array_map(function (array $src) use ($mutedKeySet) {
            return [
                'key' => $src['key'],
                'label' => $src['label'],
                'icon' => $src['icon'],
                'can_mute' => (bool) $src['can_mute'],
                'muted' => $src['can_mute'] && isset($mutedKeySet[$src['key']]),
            ];
        }, $roleSources);

        $baseQuery = Notification::query()
            ->where('user_id', $user->id)
            ->visible()
            ->excludingMutedFor($user);

        $totalCount = (clone $baseQuery)->count();
        $unreadCount = (clone $baseQuery)->where('is_read', false)->count();
        $hasUnseenPopup = (clone $baseQuery)
            ->where('is_read', false)
            ->whereNull('popup_shown_at')
            ->exists();

        $itemsQuery = (clone $baseQuery)->orderByDesc('id');
        if (strtolower($filter) === 'unread') {
            $itemsQuery->where('is_read', false);
        }

        $rows = $itemsQuery->take($limit)->get();

        $items = $rows->map(function (Notification $n) use ($user) {
            $sourceKey = $n->source_key;
            $sourceLabel = $n->source_label;
            if (!$sourceKey || !$sourceLabel) {
                [$k, $l] = self::inferSourceMetadata((string) $n->type, $user->role);
                $sourceKey = $sourceKey ?: $k;
                $sourceLabel = $sourceLabel ?: $l;
            }

            $entityKey = (!empty($n->source_entity_type) && !empty($n->source_entity_id))
                ? "{$n->source_entity_type}:{$n->source_entity_id}"
                : null;
            $entityLabel = $n->meta['shop_name'] ?? $n->meta['entity_label'] ?? null;

            return [
                'id' => (int) $n->id,
                'type' => (string) $n->type,
                'title' => (string) $n->title,
                'message' => (string) $n->message,
                'severity' => (string) ($n->severity ?: 'info'),
                'source_key' => (string) $sourceKey,
                'source_label' => (string) $sourceLabel,
                'source_entity_key' => $entityKey,
                'source_entity_label' => $entityLabel ? (string) $entityLabel : null,
                'icon' => self::iconForSource($sourceKey, (string) ($n->severity ?: 'info')),
                'is_read' => (bool) $n->is_read,
                'can_mute' => $sourceKey !== 'account_moderation',
                'action_url' => $n->action_url,
                'time_ago' => $n->created_at ? $n->created_at->diffForHumans() : 'Just now',
                'created_at_iso' => optional($n->created_at)->toIso8601String(),
            ];
        })->values()->all();

        return [
            'authenticated' => true,
            'role' => strtolower((string) $user->role),
            'unread_count' => $unreadCount,
            'total_count' => $totalCount,
            'has_unseen_popup' => $hasUnseenPopup,
            'items' => $items,
            'sources' => $sources,
            'entity_mutes' => $entityMutes,
        ];
    }
}
