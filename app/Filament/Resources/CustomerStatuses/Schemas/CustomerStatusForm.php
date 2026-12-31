<?php

namespace App\Filament\Resources\CustomerStatuses\Schemas;

use App\Models\CustomerStatus;
use App\Support\CustomerStatusCatalog;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class CustomerStatusForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Status')
                    ->icon(Heroicon::OutlinedTag)
                    ->description('This status is fixed, because it moves the customer file and feeds targets and incentives.')
                    ->schema([
                        TextInput::make('name')
                            ->label(fn (?CustomerStatus $record): string => (CustomerStatusCatalog::FIELDS[$record?->field]['label'] ?? 'Customer').' status')
                            ->disabled(),

                        Toggle::make('reason_required')
                            ->label('Reason is mandatory')
                            ->inline(false)
                            ->helperText('Applies while the status has active reasons below.'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('Reasons')
                    ->icon(Heroicon::OutlinedListBullet)
                    ->description('The second dropdown, shown once this status is picked. Leave it empty to skip the second dropdown. Files that already carry a reason keep it when you delete it here.')
                    ->schema([
                        Repeater::make('reasons')
                            ->relationship()
                            ->hiddenLabel()
                            ->schema([
                                TextInput::make('name')
                                    ->label('Reason')
                                    ->required()
                                    ->trim()
                                    ->maxLength(120)
                                    ->distinct()
                                    ->columnSpan(3),

                                Toggle::make('is_active')
                                    ->label('Active')
                                    ->default(true)
                                    ->inline(false),
                            ])
                            ->columns(4)
                            ->orderColumn('sort_order')
                            ->reorderableWithButtons()
                            ->addActionLabel('Add a reason')
                            ->defaultItems(0)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
