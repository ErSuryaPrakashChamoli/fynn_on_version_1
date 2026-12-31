<?php

namespace App\Filament\Resources\CustomerStatuses\Pages;

use App\Filament\Resources\CustomerStatuses\CustomerStatusResource;
use Filament\Resources\Pages\EditRecord;

class EditCustomerStatus extends EditRecord
{
    protected static string $resource = CustomerStatusResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
