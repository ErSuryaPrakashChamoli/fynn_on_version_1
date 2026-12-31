<?php

namespace App\Filament\Resources\Leads\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Schema;

class LeadInfolist
{
    public static function configure(Schema $schema): Schema
    {

        return $schema
            ->components([

                Fieldset::make('Lead Information')
                    ->columnSpanFull()
                    ->columns(4) // ← This is the missing part
                    ->extraAttributes([
                        'class' => 'bg-blue-100 border-2 border-blue-400 rounded-xl p-5 shadow',
                    ])
                    ->schema([

                        TextEntry::make('customer_name')
                            ->label('Prospect Name'),

                        TextEntry::make('mobile_no')
                            ->label('Mobile Number'),

                        TextEntry::make('email')
                            ->label('Email Address'),

                        TextEntry::make('pan_number')
                            ->label('PAN Number'),

                        TextEntry::make('current_location'),

                        TextEntry::make('job_location'),

                        TextEntry::make('salary')
                            ->money('INR'),

                        TextEntry::make('employee.emp_name')
                            ->label('Assigned Employee'),

                        TextEntry::make('follow_up_type'),

                        TextEntry::make('status')
                            ->badge(),

                        TextEntry::make('status_reason')
                            ->label('Status Reason')
                            ->placeholder('-'),

                        TextEntry::make('next_follow_up_date')
                            ->date(),

                        TextEntry::make('remarks')
                            ->label('Feedback Remarks')
                            ->columnSpanFull(),

                    ]),

                Fieldset::make('Conversion Status')
                    ->columnSpanFull()
                    ->columns(2) // ← This is the missing part
                    ->extraAttributes([
                        'class' => 'bg-green-100 border-2 border-green-400 rounded-xl p-5 shadow',
                    ])
                    ->schema([

                        TextEntry::make('is_converted')
                            ->label('Status')
                            ->badge()
                            ->color(fn ($state) => $state ? 'success' : 'warning')
                            ->formatStateUsing(fn ($state) => $state ? 'Converted' : 'Pending'),

                        TextEntry::make('convertedCustomer.application_no')
                            ->label('Application No')
                            ->icon('heroicon-o-document-text')
                            ->iconColor('success')
                            ->badge()
                            ->color('success')
                            ->placeholder('N/A')
                            ->copyable(),
                    ]),

                Fieldset::make('System Information')
                    ->columnSpanFull()
                    ->columns(2) // ← This is the missing part
                    ->extraAttributes([
                        'class' => 'bg-yellow-100 border-2 border-yellow-400 rounded-xl p-5 shadow',
                    ])
                    ->schema([
                        TextEntry::make('created_at')
                            ->label('Created On')
                            ->dateTime()
                            ->icon('heroicon-o-calendar-days')
                            ->iconColor('amber')
                            ->extraAttributes(['class' => 'text-xs text-amber-950 font-medium']),

                        TextEntry::make('updated_at')
                            ->label('Last Updated')
                            ->dateTime()
                            ->icon('heroicon-o-arrow-path')
                            ->iconColor('amber')
                            ->extraAttributes(['class' => 'text-xs text-amber-950 font-medium']),
                    ]),

            ]);
    }
}
