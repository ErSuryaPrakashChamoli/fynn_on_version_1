<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Filament\Actions\DataDownloadApproval;
use App\Filament\Actions\DropFollowUpActions;
use App\Filament\Actions\ListingStatusPicker;
use App\Filament\Exports\LeadExporter;
use App\Filament\Imports\LeadImporter;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Employee;
use App\Models\Lead;
use App\Support\EmployeeOptions;
use App\Support\LeadListingPeriod;
use App\Support\LeadStatusCatalog;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ImportAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LeadsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->description(fn (mixed $livewire): string => LeadListingPeriod::describe(data_get($livewire, 'leadStatus')))
            ->columns([
                TextColumn::make('customer_name')
                    ->label('Prospect Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('employee.emp_name')
                    ->label('Case Owner')
                    ->placeholder('Unassigned')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('employee.emp_id')
                    ->label('Emp ID')
                    ->placeholder('-')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('mobile_no')
                    ->label('Mobile No')
                    ->formatStateUsing(function (?string $state): string {
                        if (blank($state) || strlen($state) < 4) {
                            return $state ?? '-';
                        }

                        return 'XXXXXX'.substr($state, -4);
                    })
                    ->searchable()
                    ->sortable(),

                TextColumn::make('job_location')
                    ->label('Job Location')
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status_reason')
                    ->label('Status Reason')
                    ->placeholder('-')
                    ->wrap()
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('remarks')
                    ->label('Feedback Remarks')
                    ->placeholder('-')
                    ->limit(40)
                    ->tooltip(fn (Lead $record): ?string => $record->remarks)
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('salary')
                    ->label('Salary')
                    ->formatStateUsing(fn ($state): string => indianAmount($state))
                    ->placeholder('-')
                    ->alignRight()
                    ->sortable(),

                TextColumn::make('next_follow_up_date')
                    ->label('Next Follow Up')
                    ->dateTime('d M Y h:i A')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created On')
                    ->dateTime('d M Y h:i A')
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('convertToCustomer')
                    ->label('Convert')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    // Interested, Eligible or Eligible for Other Bank leads only.
                    ->visible(fn (Lead $record) => $record->isConvertible())
                    ->requiresConfirmation()
                    ->modalHeading('Convert Lead to Customer Profile?')
                    ->modalDescription('This will check the PAN number for duplicates and take you to the Customer creation form. If the PAN already belongs to an existing customer, you will need to request admin approval before proceeding.')
                    ->action(function (Lead $record) {

                        $missingFields = $record->missingConversionFields();

                        if (! empty($missingFields)) {
                            Notification::make()
                                ->title('Lead cannot be converted')
                                ->body('Please fill the following field(s): '.implode(', ', $missingFields))
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        // Hand off to the standard Customer creation form, which
                        // runs the same PAN duplicate check and admin approval
                        // flow used everywhere else customers are created.
                        return redirect(CustomerResource::getUrl('create', [
                            'lead' => $record->id,
                        ]));
                    }),

                DropFollowUpActions::record(fn (Lead $record) => $record->followUps()->latest('id')->first()),

                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // DeleteBulkAction::make(),

                    DropFollowUpActions::bulk(fn (Collection $records) => $records
                        ->map(fn (Lead $lead) => $lead->followUps()->latest('id')->first())
                        ->filter()),
                ]),

                DataDownloadApproval::protect(
                    ExportBulkAction::make()
                        ->exporter(LeadExporter::class)
                        ->label('Export Selected'),
                    'leads',
                ),
            ])
            ->filters([

                SelectFilter::make('employee_id')
                    ->label('Case Owner')
                    ->multiple()
                    ->options(fn (): array => EmployeeOptions::visibleTo())
                    ->query(
                        fn (Builder $query, array $data) => $query->when(
                            filled($data['values'] ?? null),
                            fn (Builder $query) => $query->whereIn('employee_id', $data['values'])
                        )
                    ),

                SelectFilter::make('status')
                    ->label('Status')
                    ->multiple()
                    ->options(fn (): array => LeadStatusCatalog::current()->all()),

                SelectFilter::make('bank_id')
                    ->label('Bank')
                    ->multiple()
                    ->relationship('bank', 'bank_name'),

                SelectFilter::make('manager_id')
                    ->label('Manager')
                    ->multiple()
                    ->options(fn (): array => EmployeeOptions::forDesignation(Employee::DESIGNATION_MANAGER))
                    ->query(
                        fn (Builder $query, array $data) => $query->when(
                            filled($data['values'] ?? null),
                            fn (Builder $query) => $query->whereHas(
                                'employee',
                                fn (Builder $q) => $q->whereIn('manager_id', $data['values'])
                            )
                        )
                    ),

                SelectFilter::make('team_leader_id')
                    ->label('Team Leader')
                    ->multiple()
                    ->options(fn (): array => EmployeeOptions::forDesignation(Employee::DESIGNATION_TEAM_LEADER))
                    ->query(
                        fn (Builder $query, array $data) => $query->when(
                            filled($data['values'] ?? null),
                            fn (Builder $query) => $query->whereHas(
                                'employee',
                                fn (Builder $q) => $q->whereIn('superviser_id', $data['values'])
                            )
                        )
                    ),

                SelectFilter::make('caller_id')
                    ->label('Caller')
                    ->multiple()
                    ->options(fn (): array => EmployeeOptions::forDesignation(Employee::DESIGNATION_CALLER))
                    ->query(
                        fn (Builder $query, array $data) => $query->when(
                            filled($data['values'] ?? null),
                            fn (Builder $query) => $query->whereIn('employee_id', $data['values'])
                        )
                    ),

                Filter::make('next_follow_up_date')
                    ->label('Next Follow Up')
                    ->schema([
                        DatePicker::make('follow_up_from')->label('From'),
                        DatePicker::make('follow_up_until')->label('To'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(
                            $data['follow_up_from'] ?? null,
                            fn (Builder $query, $date) => $query->whereDate('next_follow_up_date', '>=', $date),
                        )
                        ->when(
                            $data['follow_up_until'] ?? null,
                            fn (Builder $query, $date) => $query->whereDate('next_follow_up_date', '<=', $date),
                        ))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['follow_up_from'] ?? null) {
                            $indicators[] = 'Follow up from: '.Carbon::parse($data['follow_up_from'])->format('d M Y');
                        }

                        if ($data['follow_up_until'] ?? null) {
                            $indicators[] = 'Follow up to: '.Carbon::parse($data['follow_up_until'])->format('d M Y');
                        }

                        return $indicators;
                    }),

                Filter::make('salary')
                    ->label('Salary')
                    ->schema([
                        TextInput::make('salary_from')
                            ->label('Min Salary')
                            ->indianAmount(),
                        TextInput::make('salary_until')
                            ->label('Max Salary')
                            ->indianAmount(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $salaryFrom = self::salaryBound($data['salary_from'] ?? null);
                        $salaryUntil = self::salaryBound($data['salary_until'] ?? null);

                        return $query
                            ->when($salaryFrom !== null, fn (Builder $query) => $query->where('salary', '>=', $salaryFrom))
                            ->when($salaryUntil !== null, fn (Builder $query) => $query->where('salary', '<=', $salaryUntil));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (($salaryFrom = self::salaryBound($data['salary_from'] ?? null)) !== null) {
                            $indicators[] = 'Salary from: '.indianAmount($salaryFrom);
                        }

                        if (($salaryUntil = self::salaryBound($data['salary_until'] ?? null)) !== null) {
                            $indicators[] = 'Salary to: '.indianAmount($salaryUntil);
                        }

                        return $indicators;
                    }),

            ])
            ->modifyQueryUsing(
                // Leads added in the topbar period, narrowed to the status
                // picked beside "Export Leads".
                fn (Builder $query, mixed $livewire): Builder => LeadListingPeriod::apply(
                    $query,
                    data_get($livewire, 'leadStatus'),
                )
            )
            ->headerActions([

                ListingStatusPicker::make('leadStatus', LeadListingPeriod::statusChoices()),

                DataDownloadApproval::protect(
                    ExportAction::make()
                        ->exporter(LeadExporter::class)
                        ->label('Export Leads')
                        ->icon('heroicon-o-arrow-down-tray'),
                    'leads',
                ),

                // ImportAction::make()
                // ->importer(LeadImporter::class),

                ImportAction::make()
                    ->label('Import Leads')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('success')
                    ->importer(LeadImporter::class),

            ]);
    }

    /**
     * Filter state is read raw, so the Indian grouping typed in the box
     * ("25,000") is still there; strip it before comparing with the column.
     */
    private static function salaryBound(mixed $state): ?string
    {
        $amount = preg_replace('/[^0-9.]/', '', (string) $state);

        return is_numeric($amount) ? $amount : null;
    }
}
