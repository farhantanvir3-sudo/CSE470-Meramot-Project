<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores muted notification sources (by category key or specific shop/entity) per user.
 */
class NotificationMute extends Model
{
    use HasFactory;

    protected $table = 'notification_mutes';

    protected $fillable = [
        'user_id',
        'source_key',
        'source_label',
        'muted_until',
    ];

    protected $casts = [
        'muted_until' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeActive($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('muted_until')
                ->orWhere('muted_until', '>', now());
        });
    }
}
