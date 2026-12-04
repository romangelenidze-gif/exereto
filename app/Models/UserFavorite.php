<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserFavorite extends Model
{
    protected $fillable = [
        'user_id',
        'price_key',
        'feed',
        'sku',
        'selected_size',
        'saved_price',
        'notify_price_drop',
        'last_notified_price',
        'last_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'saved_price' => 'float',
            'notify_price_drop' => 'boolean',
            'last_notified_price' => 'float',
            'last_notified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
