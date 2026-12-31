<?php

namespace App\Filament\Resources\LeadStatuses\Schemas;

use App\Models\LeadStatus;
use App\Support\LeadListingPeriod;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class LeadStatusForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Status')
                    ->icon(Heroicon::OutlinedTag)
                    ->description(fn (?LeadStatus $record): ?string => $record?->is_system
                        ? 'A built-in status: the bureau check, conversion and reports depend on it, so it can be switched off but not renamed or deleted.'
                        : null)
                    ->schema([
                        TextInput::make('name')
                            ->label('Status')
                            ->required()
                            ->trim()
                            ->maxLength(60)
                            ->unique(ignoreRecord: true)
                            // Taken by the "All statuses" / "Other" choices of the listing.
                            ->notIn([LeadListingPeriod::ALL_STATUSES, LeadListingPeriod::OTHER_STATUSES])
                            ->disabled(fn (?LeadStatus $record): bool => $record !== null && ! $record->isDeletable())
                            ->helperText(fn (?LeadStatus $record): ?string => $record !== null && ! $record->is_system && $record->isInUse()
                                ? 'Leads already use this status, so its name is fixed.'
                                : null),

                        TextInput::make('sort_order')
                            ->label('Order')
                            ->numeric()
                            ->minValue(0)
                            ->default(fn (): int => (int) LeadStatus::query()->max('sort_order') + 1)
                            ->required()
                            ->helperText('Lower numbers appear first in the dropdown.'),

                        Toggle::make('is_active')
                            ->label('Show in the dropdown')
                            ->default(true)
                            ->disabled(fn (?LeadStatus $record): bool => $record?->name === LeadStatus::DEFAULT)
                            ->helperText(fn (?LeadStatus $record): string => $record?->name === LeadStatus::DEFAULT
                                ? 'New leads start with this status, so it is always shown.'
                                : 'Switch off to hide it from new entries. Existing leads keep it.'),

                        Toggle::make('reason_required')
                            ->label('Reason is mandatory')
                            ->default(true)
                            ->helperText('Applies once the status has reasons below.'),

                        Toggle::make('closes_follow_up')
                            ->label('Ends the follow-up')
                            ->disabled(fn (?LeadStatus $record): bool => (bool) $record?->is_system)
                            ->helperText('No next follow-up date is asked for.'),

                        Toggle::make('allows_conversion')
                            ->label('Can be converted to a customer')
                            ->disabled(fn (?LeadStatus $record): bool => (bool) $record?->is_system),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('Reasons')
                    ->icon(Heroicon::OutlinedListBullet)
                    ->description('The second dropdown, shown once this status is picked. Leave it empty to skip the second dropdown. Leads that already carry a reason keep it when you delete or rename it here.')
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
