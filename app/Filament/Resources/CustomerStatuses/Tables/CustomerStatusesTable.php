<?php

namespace App\Filament\Resources\CustomerStatuses\Tables;

use App\Models\CustomerStatus;
use App\Support\CustomerStatusCatalog;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomerStatusesTable
{
    public static function configure(Table $table): Table
    {
        $dropdowns = array_map(fn (array $field): string => $field['label'], CustomerStatusCatalog::FIELDS);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('reasons'))
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('field')
                    ->label('Dropdown')
                    ->formatStateUsing(fn (string $state): string => $dropdowns[$state] ?? $state)
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Status')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('reason_names')
                    ->label('Reasons (second dropdown)')
                    ->state(fn (CustomerStatus $record): array => $record->reasons->where('is_active', true)->pluck('name')->all())
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->placeholder('No second dropdown'),

                IconColumn::make('reason_required')
                    ->label('Mandatory')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('field')
                    ->label('Dropdown')
                    ->options($dropdowns),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
