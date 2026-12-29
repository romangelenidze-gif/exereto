<?php

namespace App\Filament\Pages;

use App\Models\PageContent;
use App\Services\MessengerFaq;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use UnitEnum;

class ManageSiteContent extends Page implements HasForms
{
    use InteractsWithForms;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Контент страниц';

    protected static ?string $title = 'Управление текстами сайта';

    protected static UnitEnum|string|null $navigationGroup = 'Настройки сайта';

    protected string $view = 'filament.pages.manage-site-content';

    private const FIELDS = ['home.hero_title', 'home.hero_subtitle', 'help.title', 'help.subtitle'];

    public ?array $data = [];

    /** @return list<string> */
    private static function fields(): array
    {
        return [...self::FIELDS, ...array_map(static fn (string $key): string => 'messenger.'.$key, array_keys(MessengerFaq::TOPICS))];
    }

    public function mount(): void
    {
        $savedData = PageContent::whereIn('key', self::fields())->pluck('value', 'key');
        foreach (MessengerFaq::TOPICS as $key => $topic) {
            $savedData['messenger.'.$key] ??= $topic[2];
        }
        $this->form->fill(Arr::undot($savedData->all()));
    }

    public function form(Schema $schema): Schema
    {
        $answers = [];
        foreach (MessengerFaq::TOPICS as $key => $topic) {
            $answers[] = Textarea::make('messenger.'.$key)->label($topic[1])->rows(4)->required()->maxLength(1500);
        }

        return $schema
            ->components([
                Tabs::make('PagesContent')->tabs([

                    // Вкладка: Главная
                    Tab::make('Главная страница (Home)')->schema([
                        Section::make('Hero Блок')->schema([
                            TextInput::make('home.hero_title')
                                ->label('Заголовок Hero-блока')
                                ->default('Мы не продаём. Мы помогаем покупать!'),
                            Textarea::make('home.hero_subtitle')
                                ->label('Подзаголовок Hero-блока')
                                ->rows(3)
                                ->default('Сравнивайте цены и переходите в магазины партнёров.'),
                        ]),
                    ]),

                    // Вкладка: Центр помощи
                    Tab::make('Центр помощи (Help)')->schema([
                        Section::make('Заголовки и описания')->schema([
                            TextInput::make('help.title')
                                ->label('Заголовок страницы Help')
                                ->default('Центр помощи'),
                            Textarea::make('help.subtitle')
                                ->label('Подзаголовок страницы Help')
                                ->rows(2),
                        ]),
                    ]),
                    Tab::make('Messenger · KA')->schema($answers),
                ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $fields = Arr::only(Arr::dot($this->form->getState()), self::fields());

        foreach ($fields as $key => $value) {
            $pageSlug = explode('.', $key, 2)[0];

            PageContent::updateOrCreate(
                ['key' => $key],
                [
                    'page_slug' => $pageSlug,
                    'value' => (string) $value,
                ]
            );

            Cache::forget("page_text_{$key}");
        }

        Notification::make()
            ->title('Контент страниц успешно обновлен')
            ->success()
            ->send();
    }
}
