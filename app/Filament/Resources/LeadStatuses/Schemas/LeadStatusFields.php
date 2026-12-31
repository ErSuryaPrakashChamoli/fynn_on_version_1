<?php

namespace App\Filament\Resources\LeadStatuses\Schemas;

use App\Models\FollowUp;
use App\Models\Lead;
use App\Support\LeadStatusCatalog;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * The status dropdown and the reason dropdown that depends on it, shared by
 * every form that logs a lead follow-up. $current returns the Lead or
 * FollowUp holding the values in force, so an option switched off or
 * deleted since can still be saved unchanged.
 */
class LeadStatusFields
{
    public static function status(Closure $current): Select
    {
        return Select::make('status')
            ->label('Status')
            ->options(fn (Select $component): array => LeadStatusCatalog::current()->options($component->evaluate($current)?->status))
            ->required()
            ->live()
            ->afterStateUpdated(function (?string $state, Set $set): void {
                $set('status_reason', null);

                if ($state !== 'Eligible for Other Bank') {
                    $set('bank_id', null);
                }

                if (LeadStatusCatalog::current()->closesFollowUp($state)) {
                    $set('next_follow_up_date', null);
                }
            });
    }

    public static function reason(Closure $current): Select
    {
        $options = function (Select $component, Get $get) use ($current): array {
            $record = $component->evaluate($current);

            return self::reasonOptions($get('status'), $record);
        };

        return Select::make('status_reason')
            ->label(fn (Get $get): string => filled($get('status')) ? "Why {$get('status')}?" : 'Reason')
            ->validationAttribute('reason')
            ->options($options)
            ->visible(fn (Select $component, Get $get): bool => $options($component, $get) !== [])
            ->required(fn (Get $get): bool => LeadStatusCatalog::current()->requiresReason($get('status')))
            // Saved even when hidden, so moving to a status without reasons
            // clears the reason of the previous one.
            ->dehydratedWhenHidden()
            ->dehydrateStateUsing(fn (?string $state, Select $component, Get $get): ?string => array_key_exists((string) $state, $options($component, $get)) ? $state : null);
    }

    /** Whether $status still expects a next follow-up date. */
    public static function expectsNextFollowUp(?string $status): bool
    {
        return ! LeadStatusCatalog::current()->closesFollowUp($status);
    }

    /**
     * @return array<string, string>
     */
    private static function reasonOptions(?string $status, Lead|FollowUp|null $record): array
    {
        return LeadStatusCatalog::current()->reasonOptions(
            $status,
            $record?->status === $status ? $record?->status_reason : null,
        );
    }
}
