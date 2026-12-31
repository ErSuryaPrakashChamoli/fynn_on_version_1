<?php

namespace App\Filament\Resources\CustomerStatuses\Schemas;

use App\Models\Customer;
use App\Support\CustomerStatusCatalog;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The "Why ...?" dropdown that depends on a customer status dropdown, shared
 * by the journey form and the eligibility actions.
 */
class CustomerStatusFields
{
    /**
     * @param  string  $field  the status column, a key of CustomerStatusCatalog::FIELDS
     * @param  Closure|null  $mandatoryWhile  narrows when a mandatory reason is asked for (the file's current step)
     */
    public static function reason(string $field, ?Closure $mandatoryWhile = null): Select
    {
        $options = function (Get $get, mixed $record) use ($field): array {
            $status = $get($field);

            return CustomerStatusCatalog::current()->reasonOptions(
                $field,
                $status,
                $record instanceof Customer && $record->getAttribute($field) === $status
                    ? $record->getAttribute(CustomerStatusCatalog::reasonColumn($field))
                    : null,
            );
        };

        return Select::make(CustomerStatusCatalog::reasonColumn($field))
            ->label(fn (Get $get): string => 'Why '.CustomerStatusCatalog::current()->statusLabel($field, $get($field)).'?')
            ->validationAttribute('reason')
            ->options($options)
            ->visible(fn (Get $get, mixed $record): bool => filled($get($field)) && $options($get, $record) !== [])
            ->required(fn (Select $component, Get $get): bool => CustomerStatusCatalog::current()->requiresReason($field, $get($field))
                && ($mandatoryWhile === null || $component->evaluate($mandatoryWhile)));
    }
}
