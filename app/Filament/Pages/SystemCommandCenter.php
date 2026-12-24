<?php

namespace App\Filament\Pages;

use App\Services\Feeds\TranslationPilotQuota;
use App\Services\LlmStatistics;
use App\Services\SystemMonitorService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use UnitEnum;

class SystemCommandCenter extends Page
{
    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $navigationLabel = 'Командный пункт';

    protected static ?string $title = 'Командный пункт — мониторинг системы';

    protected static UnitEnum|string|null $navigationGroup = null;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.system-command-center';

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, mixed>|null */
    public ?array $lastLlmProbe = null;

    public function mount(): void
    {
        $this->loadData();
    }

    public function loadData(): void
    {
        $this->data = app(SystemMonitorService::class)->getDashboardData();
        $this->data['title_counts'] = LlmStatistics::catalogTitles();
        $this->data['title_batches'] = LlmStatistics::titleBatches();
        $this->data['pilot_quota'] = app(TranslationPilotQuota::class)->usage();
    }

    public function captureNow(): void
    {
        app(SystemMonitorService::class)->captureSnapshot();
        $this->loadData();

        Notification::make()
            ->title('Срез телеметрии обновлён')
            ->success()
            ->send();
    }

    public function runLlmProbe(): void
    {
        $res = app(SystemMonitorService::class)->probeLlmLive();
        $this->lastLlmProbe = $res;
        $this->loadData();

        if ($res['ok']) {
            Notification::make()
                ->title("LLM OK ({$res['ms']} мс, {$res['model']})")
                ->body($res['sample'])
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title("LLM Ошибка ({$res['ms']} мс)")
                ->body((string) $res['error'])
                ->danger()
                ->send();
        }
    }

    public function sendTestTelegram(): void
    {
        $svc = app(SystemMonitorService::class);
        $html = $svc->buildDailyDigestHtml(false);
        $res = $svc->sendTelegramRaw($html);

        if ($res['ok']) {
            Notification::make()
                ->title('Сводка отправлена в Telegram')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title('Не удалось отправить в Telegram')
                ->body((string) $res['error'])
                ->danger()
                ->send();
        }
    }

    public function clearSlowEvents(): void
    {
        if (Schema::hasTable('system_slow_events')) {
            DB::table('system_slow_events')->truncate();
        }
        $this->loadData();

        Notification::make()
            ->title('Журнал медленных запросов очищен')
            ->success()
            ->send();
    }
}
