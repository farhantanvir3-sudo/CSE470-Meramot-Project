<?php

namespace App\Models;

use App\Support\BdTime;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * ============================================================================
 * FEATURE R5: Real-Time Admin-to-Rider WebSocket Support Chat
 * ============================================================================
 * Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
 * Sprint: Sprint 4 (Dec 10 – Dec 20, 2026)
 * Architectural Layer: Model (RiderChatMessage)
 * Associated Controller: RiderChatController
 * View: resources/views/support/rider-chat.blade.php
 * ============================================================================
 */
class RiderChatMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_job_id',
        'sender_user_id',
        'sender_role',
        'recipient_user_id',
        'message',
    ];

    protected $casts = [
        'delivery_job_id' => 'integer',
        'sender_user_id' => 'integer',
        'recipient_user_id' => 'integer',
    ];

    public function deliveryJob()
    {
        return $this->belongsTo(DeliveryJob::class, 'delivery_job_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function getMessageTextAttribute(): ?string
    {
        return $this->attributes['message'] ?? null;
    }

    /**
     * Format chat message into the canonical R5 API & Pusher payload.
     *
     * @return array<string, mixed>
     */
    public function toChatPayload(int $riderId): array
    {
        return [
            'id' => (int) $this->id,
            'delivery_job_id' => $this->delivery_job_id !== null ? (int) $this->delivery_job_id : null,
            'rider_id' => $riderId,
            'sender_user_id' => (int) $this->sender_user_id,
            'sender_name' => (string) ($this->sender?->name ?: 'Meramot User'),
            'sender_role' => strtoupper((string) $this->sender_role),
            'recipient_user_id' => (int) $this->recipient_user_id,
            'recipient_name' => (string) ($this->recipient?->name ?: 'Meramot User'),
            'message' => (string) $this->message,
            'created_at' => $this->created_at?->toIso8601String(),
            'formatted_time' => BdTime::format($this->created_at, 'd M Y, g:i A', ''),
        ];
    }
}
