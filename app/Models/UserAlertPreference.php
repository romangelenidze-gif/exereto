<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class UserAlertPreference extends Model
{
    protected $fillable = [
        'user_id',
        'email_enabled',
        'telegram_enabled',
        'push_enabled',
        'telegram_chat_id',
        'telegram_username',
        'telegram_link_token',
        'telegram_link_expires_at',
        'unsubscribe_token',
        'preferred_locale',
        'min_drop_percent',
    ];

    protected function casts(): array
    {
        return [
            'email_enabled' => 'boolean',
            'telegram_enabled' => 'boolean',
            'push_enabled' => 'boolean',
            'telegram_link_expires_at' => 'datetime',
            'min_drop_percent' => 'integer',
        ];
    }

    public static function forUser(User $user, bool $persist = true): self
    {
        $attributes = ['user_id' => $user->id];
        $defaults = [
            'email_enabled' => true,
            'telegram_enabled' => false,
            'push_enabled' => false,
            'unsubscribe_token' => Str::random(48),
            'preferred_locale' => in_array(app()->getLocale(), ['en', 'ru', 'ka', 'el'], true)
                ? app()->getLocale()
                : 'ru',
        ];

        return $persist ? self::firstOrCreate($attributes, $defaults) : self::firstOrNew($attributes, $defaults);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
