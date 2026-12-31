<?php

namespace App\Filament\Resources\LeadStatuses;

use App\Filament\Resources\LeadStatuses\Pages\CreateLeadStatus;
use App\Filament\Resources\LeadStatuses\Pages\EditLeadStatus;
use App\Filament\Resources\LeadStatuses\Pages\ListLeadStatuses;
use App\Filament\Resources\LeadStatuses\Schemas\LeadStatusForm;
use App\Filament\Resources\LeadStatuses\Tables\LeadStatusesTable;
use App\Models\LeadStatus;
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
 * Leads → Lead Statuses: the Admin's control of both lead dropdowns, the
 * status and the reasons offered under each one.
 */
class LeadStatusResource extends Resource
{
    protected static ?string $model = LeadStatus::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookmarkSquare;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?string $navigationLabel = 'Lead Statuses';

    protected static ?string $modelLabel = 'lead status';

    protected static ?string $pluralModelLabel = 'lead statuses';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 9;

    public static function form(Schema $schema): Schema
    {
        return LeadStatusForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LeadStatusesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeadStatuses::route('/'),
            'create' => CreateLeadStatus::route('/create'),
            'edit' => EditLeadStatus::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->hasRole('Admin');
    }

    /**
     * Built-in statuses and ones leads already carry are switched off, not
     * deleted. Overridden here rather than in canDelete(), which the delete
     * buttons never ask.
     */
    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::canAccess() && $record instanceof LeadStatus && $record->isDeletable()
            ? Response::allow()
            : Response::deny('This status is built in or already used by leads. Switch it off instead.');
    }
}
