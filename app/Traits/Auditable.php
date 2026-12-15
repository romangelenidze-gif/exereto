<?php

namespace App\Traits;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(function (Model $model): void {
            self::recordAudit($model, 'Создание', $model->getAttributes());
        });

        static::updated(function (Model $model): void {
            self::recordAudit($model, 'Обновление', $model->getChanges());
        });

        static::deleted(function (Model $model): void {
            self::recordAudit($model, 'Удаление', $model->getAttributes());
        });
    }

    /** @param array<string, mixed> $attributes */
    private static function recordAudit(Model $model, string $action, array $attributes): void
    {
        AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action.' записи '.class_basename($model),
            'auditable_type' => $model::class,
            'auditable_id' => $model->getKey(),
            'details' => Arr::except($attributes, $model->getHidden()),
        ]);
    }
}
