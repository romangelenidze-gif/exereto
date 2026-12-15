<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

class AuditLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'action',
        'auditable_type',
        'auditable_id',
        'details',
    ];

    protected $casts = [
        'details' => 'array',
    ];

    /** @return Attribute<array<string, mixed>|null, never> */
    protected function details(): Attribute
    {
        // Older audit rows may still contain credentials stored before filtering was introduced.
        return Attribute::get(fn (?string $value): ?array => $value === null
            ? null
            : Arr::except($this->fromJson($value) ?? [], ['password', 'remember_token']));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditable()
    {
        return $this->morphTo();
    }
}
