<?php

namespace App\Filament\Resources\FollowUps\Tables;

use App\Filament\Actions\DropFollowUpActions;
use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Models\Customer;
use App\Models\CustomerAssignment;
use App\Models\FollowUp;
use App\Support\EmployeeOptions;
use App\Support\LeadStatusCatalog;
use App\Support\SelectedMonth;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class FollowUpsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('next_follow_up_date', 'asc')
            ->columns([

                TextColumn::make('display_name')
                    ->label('Customer')
                    // Name comes from the customer, AI record or lead this
                    // follow-up hangs off, so sort by the customer name and
                    // fall back to the row order for the other two sources.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        Customer::query()
                            ->select('customer_name')
                            ->whereColumn('customers.id', 'follow_ups.customer_id')
                            ->limit(1),
                        $direction,
                    )),

                TextColumn::make('customer.mobile_no')
                    ->label('Mobile')
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('follow_up_type')
                    ->badge()
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->sortable()
                    ->color(fn (?string $state): string => match ($state) {
                        'Interested', 'Eligible' => 'success',
                        'Pending', 'Call Back' => 'warning',
                        'Eligible for Other Bank' => 'info',
                        CustomerAssignment::BUREAU_CHECK_STATUS => 'primary',
                        'Not Interested', 'Not Eligible', 'Dropped', 'Lost' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('status_reason')
                    ->label('Status Reason')
                    ->placeholder('-')
                    ->wrap()
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('bank.bank_name')
                    ->label('Bank')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('remarks')
                    ->label('Remarks')
                    ->placeholder('-')
                    ->limit(60)
                    ->tooltip(fn (FollowUp $record): ?string => $record->remarks)
                    ->wrap()
                    ->searchable()
                    ->sortable(),

                // TextColumn::make('next_follow_up_date')
                //     ->date(),

                TextColumn::make('next_follow_up_date')
                    ->label('Next Follow Up')
                    ->dateTime('d M Y h:i A')
                    ->sortable()
                    ->badge()
                    ->color(function (?string $state): string {
                        if (blank($state)) {
                            return 'gray';
                        }

                        $date = Carbon::parse($state);

                        if ($date->isPast() && ! $date->isToday()) {
                            return 'danger';
                        }

                        return $date->isToday() ? 'warning' : 'gray';
                    }),

                TextColumn::make('follow_up_count')
                    ->label('Follow-ups')
                    ->badge()
                    ->color('gray')
                    ->alignCenter()
                    ->sortable()
                    ->tooltip('How many times this prospect has been followed up in total'),

                TextColumn::make('employee.emp_name')
                    ->label('Followed By')
                    ->placeholder('Admin')
                    ->description(fn (FollowUp $record): ?string => $record->employee?->emp_id)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('employee.emp_id')
                    ->label('Emp ID')
                    ->placeholder('-')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Created On')
                    ->dateTime('d M Y h:i A')
                    ->sortable(),

                // TextColumn::make('created_at')
                //     ->dateTime()

                //

                // Action::make('follow_up')
                // ->label('Follow Up')
                // ->icon('heroicon-o-phone')
                // ->color('primary')
                // ->url(fn ($record) => FollowUpResource::getUrl('create', [
                // 'customer' => $record->id,
                // ]))

            ])
            ->defaultPaginationPageOption(5)
            ->filters([
                SelectFilter::make('employee_id')
                    ->label('Followed By')
                    ->multiple()
                    ->options(fn (): array => EmployeeOptions::visibleTo()),

                SelectFilter::make('status')
                    ->label('Status')
                    ->multiple()
                    ->options(fn (): array => LeadStatusCatalog::current()->all()),

                SelectFilter::make('follow_up_type')
                    ->label('Type')
                    ->multiple()
                    ->options([
                        'Call' => 'Call',
                        'WhatsApp' => 'WhatsApp',
                        'Email' => 'Email',
                        'Visit' => 'Visit',
                    ]),

                SelectFilter::make('bank_id')
                    ->label('Bank')
                    ->multiple()
                    ->relationship('bank', 'bank_name'),

                Filter::make('overdue')
                    ->label('Overdue only')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query
                        ->whereNotNull('follow_ups.next_follow_up_date')
                        ->where('follow_ups.next_follow_up_date', '<', now())),
            ])
            ->modifyQueryUsing(
                fn (Builder $query) => $query
                    ->latestPerSubject()
                    ->withFollowUpCount()
                    ->whereBetween('follow_ups.created_at', SelectedMonth::range())
            )
            ->recordActions([
                EditAction::make(),

                Action::make('log')
                    ->label('Log')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->modalHeading(fn (FollowUp $record): string => 'Follow-up log — '.$record->display_name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (FollowUp $record) => view(
                        'filament.follow-ups.history',
                        ['history' => $record->historyForSubject(), 'current' => $record],
                    )),
                //   Action::make('followup')
                //     ->label('Follow Up')
                //     ->icon('heroicon-o-phone')
                //     ->color('warning')
                //     ->url(fn ($record) => FollowUpResource::getUrl('create', [
                //         'customer' => $record->id,
                //     ])),

                Action::make('followup')
                    ->label('Follow Up')
                    ->icon('heroicon-o-phone')
                    ->color('warning')
                    ->url(fn ($record) => FollowUpResource::getUrl('create', filled($record->customer_id)
                        ? ['customer' => $record->customer_id]
                        : ['ai_customer_record' => $record->ai_customer_record_id])),

                DropFollowUpActions::record(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DropFollowUpActions::bulk(),

                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
