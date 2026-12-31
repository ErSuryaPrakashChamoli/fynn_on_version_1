<?php

namespace App\Filament\Resources\CustomerStatuses;

use App\Filament\Resources\CustomerStatuses\Pages\EditCustomerStatus;
use App\Filament\Resources\CustomerStatuses\Pages\ListCustomerStatuses;
use App\Filament\Resources\CustomerStatuses\Schemas\CustomerStatusForm;
use App\Filament\Resources\CustomerStatuses\Tables\CustomerStatusesTable;
use App\Models\CustomerStatus;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Customers → Customer Statuses: the Admin's control of the reasons offered
 * under each customer journey status. The statuses themselves are fixed.
 */
class CustomerStatusResource extends Resource
{
    protected static ?string $model = CustomerStatus::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSwatch;

    protected static string|UnitEnum|null $navigationGroup = 'Customers';

    protected static ?string $navigationLabel = 'Customer Statuses';

    protected static ?string $modelLabel = 'customer status';

    protected static ?string $pluralModelLabel = 'customer statuses';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return CustomerStatusForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustomerStatusesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomerStatuses::route('/'),
            'edit' => EditCustomerStatus::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->hasRole('Admin');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return Response::deny('Customer statuses are fixed. Edit the reasons under them instead.');
    }
}
