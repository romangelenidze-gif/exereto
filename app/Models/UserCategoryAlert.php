<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserCategoryAlert extends Model
{
    protected $fillable = [
        'user_id',
        'category_slug',
        'category_name',
        'min_drop_percent',
        'max_price_eur',
        'in_stock_only',
        'last_notified_at',
        'last_notified_keys',
    ];

    protected function casts(): array
    {
        return [
            'min_drop_percent' => 'integer',
            'max_price_eur' => 'float',
            'in_stock_only' => 'boolean',
            'last_notified_at' => 'datetime',
            'last_notified_keys' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}