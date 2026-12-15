<?php

namespace App\Filament\Resources\CustomerResource\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CustomerForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Информация о клиенте')
                    ->schema([
                        TextInput::make('customer_number')
                            ->label('Номер клиента')
                            ->default(fn () => 'CUST-'.strtoupper(substr(md5((string) time()), 0, 8)))
                            ->required()
                            ->unique(ignoreRecord: true),

                        TextInput::make('first_name')
                            ->label('Имя')
                            ->required(),

                        TextInput::make('last_name')
                            ->label('Фамилия')
                            ->dehydrateStateUsing(fn (?string $state): string => $state ?? ''),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->unique(ignoreRecord: true),

                        TextInput::make('phone')
                            ->label('Телефон')
                            ->tel()
                            ->dehydrateStateUsing(fn (?string $state): string => $state ?? ''),

                        TextInput::make('country')
                            ->label('Страна'),
                    ])->columns(2),
            ]);
    }
}
