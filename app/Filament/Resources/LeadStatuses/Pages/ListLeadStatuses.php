<?php

namespace App\Filament\Resources\LeadStatuses\Pages;

use App\Filament\Concerns\HasColumnHeaderFilters;
use App\Filament\Resources\LeadStatuses\LeadStatusResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLeadStatuses extends ListRecords
{
    use HasColumnHeaderFilters;

    protected static string $resource = LeadStatusResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
