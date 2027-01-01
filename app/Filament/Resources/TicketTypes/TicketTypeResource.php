<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\TicketTypes;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\SAO\Filament\Resources\TicketTypes\Pages\CreateTicketType;
use Laraplate\SAO\Filament\Resources\TicketTypes\Pages\EditTicketType;
use Laraplate\SAO\Filament\Resources\TicketTypes\Pages\ListTicketTypes;
use Laraplate\SAO\Filament\Resources\TicketTypes\Schemas\TicketTypeForm;
use Laraplate\SAO\Filament\Resources\TicketTypes\Tables\TicketTypesTable;
use Laraplate\SAO\Models\TicketType;
use Override;
use UnitEnum;

final class TicketTypeResource extends Resource
{
    use HasTranslatedResourceLabels;

    protected static ?string $model = TicketType::class;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.ticketing';

    #[Override]
    protected static ?int $navigationSort = 40;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'sao/ticket-types';
    }

    public static function form(Schema $schema): Schema
    {
        return TicketTypeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TicketTypesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTicketTypes::route('/'),
            'create' => CreateTicketType::route('/create'),
            'edit' => EditTicketType::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
