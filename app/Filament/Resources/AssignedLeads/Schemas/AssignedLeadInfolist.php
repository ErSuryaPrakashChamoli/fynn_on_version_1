<?php

namespace App\Filament\Resources\AssignedLeads\Schemas;

use App\Models\CustomerAssignment;
use App\Support\AiRecordProspectFields;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

class AssignedLeadInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([

                Section::make('AI Extracted Data')
                    ->icon(Heroicon::OutlinedSparkles)
                    ->description('This lead has not been approved into a customer profile yet. Contact details below come directly from the AI-extracted document.')
                    ->columnSpanFull()
                    ->visible(fn ($record) => filled($record->ai_customer_record_id))
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('aiCustomerRecord.schema.name')
                                    ->label('Configuration')
                                    ->placeholder('-'),

                                TextEntry::make('aiCustomerRecord.status')
                                    ->label('Review Status')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => $state ? ucfirst($state) : '-')
                                    ->color(fn (?string $state): string => match ($state) {
                                        'approved' => 'success',
                                        'review' => 'warning',
                                        'rejected' => 'danger',
                                        default => 'gray',
                                    }),

                                TextEntry::make('aiCustomerRecord.confidence_score')
                                    ->label('Confidence')
                                    ->placeholder('-')
                                    ->formatStateUsing(fn ($state) => number_format((float) $state * 100, 1).'%'),
                            ]),

                        Fieldset::make('Extracted Fields')
                            ->columnSpanFull()
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                            ->schema(fn (CustomerAssignment $record): array => static::extractedFieldEntries($record)),
                    ]),

                Section::make('Customer Details')
                    ->icon(Heroicon::OutlinedUser)
                    ->columnSpanFull()
                    ->visible(fn ($record) => filled($record->customer_id))
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('customer.customer_name')
                                    ->label('Customer Name'),

                                TextEntry::make('customer.mobile_no')
                                    ->label('Mobile'),

                                TextEntry::make('customer.email')
                                    ->label('Email')
                                    ->placeholder('-'),

                                TextEntry::make('customer.pan_number')
                                    ->label('PAN')
                                    ->badge(),

                                TextEntry::make('customer.current_location')
                                    ->label('Current Location'),

                                TextEntry::make('customer.residence_location')
                                    ->label('Residence Location'),

                                TextEntry::make('customer.job_location')
                                    ->label('Job Location'),

                                TextEntry::make('customer.salary')
                                    ->label('Salary')
                                    ->money('INR'),

                                TextEntry::make('customer.eligibility_status')
                                    ->label('Eligibility')
                                    ->badge(),
                            ]),
                    ]),

                Section::make('Loan Details')
                    ->icon(Heroicon::OutlinedCurrencyRupee)
                    ->columnSpanFull()
                    ->visible(fn ($record) => filled($record->customer_id))
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('customer.loan_applied')
                                    ->label('Loan Applied'),

                                TextEntry::make('customer.bank_eligible_for')
                                    ->label('Bank Eligible For'),

                                TextEntry::make('customer.journey_status')
                                    ->label('Journey Status')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                                        'sanctioned' => 'Disbursed',
                                        'sfl' => 'SFL',
                                        'underwriting' => 'Underwriting',
                                        'approved' => 'Approved',
                                        default => $state ? ucfirst(str_replace('_', ' ', $state)) : '-',
                                    }),
                            ]),
                    ]),

                Section::make('Assignment')
                    ->icon(Heroicon::OutlinedUserCircle)
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('created_at')
                                    ->label('Assigned On')
                                    ->dateTime('d M Y h:i A'),

                                TextEntry::make('opens_count')
                                    ->label('Times Opened'),

                                TextEntry::make('last_opened_at')
                                    ->label('Last Opened')
                                    ->dateTime('d M Y h:i A')
                                    ->placeholder('Never'),

                                TextEntry::make('template_name')
                                    ->label('Template')
                                    ->badge()
                                    ->placeholder('-'),

                                TextEntry::make('employee.emp_name')
                                    ->label('Case Owner')
                                    ->placeholder('Unassigned'),

                                TextEntry::make('assignedBy.emp_name')
                                    ->label('Assigned By')
                                    ->placeholder('-'),

                                TextEntry::make('reassign_count')
                                    ->label('Times Reassigned'),

                                TextEntry::make('converted_at')
                                    ->label('Converted On')
                                    ->dateTime('d M Y h:i A')
                                    ->placeholder('Not converted'),
                            ]),
                    ]),

                Section::make('Reassignment History')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('transfers')
                            ->label('')
                            ->contained(true)
                            ->schema([
                                TextEntry::make('fromEmployee.emp_name')
                                    ->label('From')
                                    ->placeholder('-'),

                                TextEntry::make('toEmployee.emp_name')
                                    ->label('To')
                                    ->placeholder('-'),

                                TextEntry::make('transferredBy.emp_name')
                                    ->label('By')
                                    ->placeholder('-'),

                                TextEntry::make('created_at')
                                    ->label('On')
                                    ->dateTime('d M Y h:i A'),

                                TextEntry::make('reason')
                                    ->label('Reason')
                                    ->placeholder('-')
                                    ->columnSpanFull(),
                            ])
                            ->columns(4),
                    ])
                    ->visible(fn ($record) => $record->transfers()->exists()),

                Section::make('Remarks')
                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('remarks')
                            ->label('')
                            ->contained(true)
                            ->schema([
                                TextEntry::make('employee.emp_name')
                                    ->label('By')
                                    ->placeholder('-'),

                                TextEntry::make('created_at')
                                    ->label('Added On')
                                    ->dateTime('d M Y h:i A'),

                                TextEntry::make('remark')
                                    ->label('')
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),
                    ])
                    ->visible(fn ($record) => $record->remarks()->exists()),

                Section::make('Follow Up History')
                    ->icon(Heroicon::OutlinedClock)
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('customer.followUps')
                            ->label('')
                            ->contained(true)
                            ->schema(static::followUpEntrySchema())
                            ->columns(3),
                    ])
                    ->visible(fn ($record) => filled($record->customer_id) && $record->customer?->followUps()->exists()),

                Section::make('Follow Up History')
                    ->icon(Heroicon::OutlinedClock)
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('aiCustomerRecord.followUps')
                            ->label('')
                            ->contained(true)
                            ->schema(static::followUpEntrySchema())
                            ->columns(3),
                    ])
                    ->visible(fn ($record) => filled($record->ai_customer_record_id) && $record->aiCustomerRecord?->followUps()->exists()),
            ]);
    }

    /**
     * One entry per template field, in template order, then any other key
     * the record holds — e.g. an email typed in on the Follow Up form for a
     * template that has no email column.
     *
     * Built as separate entries because a single TextEntry given the whole
     * data array formats it one value at a time, which printed every field
     * as "0: value".
     *
     * @return array<int, TextEntry>
     */
    protected static function extractedFieldEntries(CustomerAssignment $record): array
    {
        $aiRecord = $record->aiCustomerRecord;
        $data = is_array($aiRecord?->data) ? $aiRecord->data : [];

        $fields = collect($aiRecord?->schema?->getFieldDefinitions() ?? [])
            ->mapWithKeys(fn (array $field): array => [(string) $field['key'] => $field]);

        foreach (array_keys($data) as $key) {
            $fields->put((string) $key, $fields->get((string) $key, ['key' => (string) $key]));
        }

        if ($fields->isEmpty()) {
            return [
                TextEntry::make('ai_fields_empty')
                    ->hiddenLabel()
                    ->state('No data extracted.')
                    ->color('gray')
                    ->columnSpanFull(),
            ];
        }

        return $fields->values()
            ->map(function (array $field, int $index) use ($data): TextEntry {
                $key = (string) $field['key'];
                $type = Str::lower((string) ($field['type'] ?? 'text'));

                return TextEntry::make("ai_field_{$index}")
                    ->label($field['label'] ?? AiRecordProspectFields::FIELDS[$key]['label'] ?? Str::headline($key))
                    ->state(static::formatExtractedValue($data[$key] ?? null, $type))
                    ->placeholder('-')
                    ->copyable(in_array($type, ['mobile', 'pan', 'email'], true))
                    ->columnSpan($type === 'long_text' ? 'full' : 1);
            })
            ->all();
    }

    protected static function formatExtractedValue(mixed $value, string $type): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_scalar($value)) {
            return json_encode($value) ?: null;
        }

        $value = (string) $value;

        if ($type === 'date') {
            try {
                return Carbon::parse($value)->format('d M Y');
            } catch (Throwable) {
                return $value;
            }
        }

        // Template number/decimal fields are amounts (see the OCR rules).
        if (in_array($type, ['number', 'decimal'], true) && is_numeric($value)) {
            return indianNumberFormat($value);
        }

        return $value;
    }

    protected static function followUpEntrySchema(): array
    {
        return [
            TextEntry::make('created_at')
                ->label('Logged On')
                ->dateTime('d M Y h:i A'),

            TextEntry::make('follow_up_type')
                ->label('Type'),

            TextEntry::make('status')
                ->badge(),

            TextEntry::make('status_reason')
                ->label('Status Reason')
                ->placeholder('-'),

            TextEntry::make('next_follow_up_date')
                ->label('Next Follow Up')
                ->dateTime('d M Y h:i A')
                ->placeholder('-'),

            TextEntry::make('remarks')
                ->label('Feedback Remarks')
                ->columnSpanFull(),
        ];
    }
}
