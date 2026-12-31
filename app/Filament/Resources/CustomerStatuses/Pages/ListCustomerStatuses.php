<?php

namespace App\Filament\Resources\CustomerStatuses\Pages;

use App\Filament\Concerns\HasColumnHeaderFilters;
use App\Filament\Resources\CustomerStatuses\CustomerStatusResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomerStatuses extends ListRecords
{
    use HasColumnHeaderFilters;

    protected static string $resource = CustomerStatusResource::class;
}
