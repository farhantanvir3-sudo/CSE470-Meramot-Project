<?php

namespace App\Models;

use App\Services\NotificationHubService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Primary In-App Notification Model backed by `user_notifications`.
 */
class Notification extends Model
{
    use HasFactory;

    protected $table = 'user_notifications';

    protected $fillable = [
        'user_id',
        'type',
        'source_key',
        'source_label',
        'source_entity_type',
        'source_entity_id',
        'order_id',
        'tracking_id',
        'severity',
        'title',
        'message',
        'action_url',
        'meta',
        'is_read',
        'popup_shown_at',
        'read_at',
        'cleared_at',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'meta' => 'array',
        'popup_shown_at' => 'datetime',
        'read_at' => 'datetime',
        'cleared_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Notification $notif) {
            if (empty($notif->source_key) || empty($notif->source_label)) {
                $role = $notif->user_id ? User::where('id', $notif->user_id)->value('role') : null;
                [$key, $label] = NotificationHubService::inferSourceMetadata(
                    (string) ($notif->type ?? ''),
                    $role ? (string) $role : null
                );
                if (empty($notif->source_key)) {
                    $notif->source_key = $key;
                }
                if (empty($notif->source_label)) {
                    $notif->source_label = $label;
                }
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function tracking()
    {
        return $this->belongsTo(Tracking::class, 'tracking_id');
    }

    public function scopeVisible($query)
    {
        if (Schema::hasColumn('user_notifications', 'cleared_at')) {
            $query->whereNull('cleared_at');
        }
        return $query;
    }

    public function scopeUnread($query)
    {
        return $query->visible()->where('is_read', false);
    }

    public function scopeExcludingMutedFor($query, ?User $user)
    {
        if (!$user || !Schema::hasTable('notification_mutes')) {
            return $query;
        }

        $mutedKeys = NotificationMute::where('user_id', $user->id)
            ->active()
            ->pluck('source_key')
            ->filter(fn ($k) => $k !== 'account_moderation')
            ->values()
            ->all();

        if (empty($mutedKeys)) {
            return $query;
        }

        if (Schema::hasColumn('user_notifications', 'source_key')) {
            $query->where(function ($q) use ($mutedKeys) {
                $q->whereNull('source_key')
                    ->orWhere('source_key', 'account_moderation')
                    ->orWhereNotIn('source_key', $mutedKeys);
            });
        }

        $entityPairs = [];
        foreach ($mutedKeys as $key) {
            if (str_contains($key, ':')) {
                [$eType, $eId] = explode(':', $key, 2);
                if ($eType !== '' && is_numeric($eId)) {
                    $entityPairs[] = [$eType, (int) $eId];
                }
            }
        }

        if (
            !empty($entityPairs)
            && Schema::hasColumn('user_notifications', 'source_entity_type')
            && Schema::hasColumn('user_notifications', 'source_entity_id')
        ) {
            $query->where(function ($q) use ($entityPairs) {
                foreach ($entityPairs as [$eType, $eId]) {
                    $q->where(function ($inner) use ($eType, $eId) {
                        $inner->whereNull('source_entity_type')
                            ->orWhere('source_entity_type', '!=', $eType)
                            ->orWhere('source_entity_id', '!=', $eId);
                    });
                }
            });
        }

        return $query;
    }
}
