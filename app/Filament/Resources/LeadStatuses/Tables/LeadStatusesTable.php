<?php

namespace App\Filament\Resources\LeadStatuses\Tables;

use App\Models\LeadStatus;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadStatusesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('reasons'))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('sort_order')
                    ->label('#')
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Status')
                    ->searchable()
                    ->sortable()
                    ->description(fn (LeadStatus $record): string => $record->is_system ? 'Built-in' : 'Added by Admin'),

                TextColumn::make('reason_names')
                    ->label('Reasons (second dropdown)')
                    ->state(fn (LeadStatus $record): array => $record->reasons->where('is_active', true)->pluck('name')->all())
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->placeholder('No second dropdown'),

                IconColumn::make('closes_follow_up')
                    ->label('Ends follow-up')
                    ->boolean()
                    ->sortable(),

                IconColumn::make('allows_conversion')
                    ->label('Convertible')
                    ->boolean()
                    ->sortable(),

                IconColumn::make('is_active')
                    ->label('Shown')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Shown in the dropdown'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
