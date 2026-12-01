<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores AI-generated workshop service suggestions powered by Gemini 4 Hydrogen.
 */
class AiServiceSuggestion extends Model
{
    use HasFactory;

    protected $table = 'ai_service_suggestions';

    protected $fillable = [
        'repair_shop_id',
        'suggested_name',
        'device_type',
        'issue_category',
        'suggested_desc',
        'suggested_price',
        'status',
    ];

    protected $casts = [
        'suggested_price' => 'decimal:2',
    ];

    public function shop()
    {
        return $this->belongsTo(RepairShop::class, 'repair_shop_id');
    }
}
