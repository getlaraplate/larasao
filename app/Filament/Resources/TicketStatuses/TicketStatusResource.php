<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\TicketStatuses;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\SAO\Filament\Resources\TicketStatuses\Pages\CreateTicketStatus;
use Laraplate\SAO\Filament\Resources\TicketStatuses\Pages\EditTicketStatus;
use Laraplate\SAO\Filament\Resources\TicketStatuses\Pages\ListTicketStatuses;
use Laraplate\SAO\Filament\Resources\TicketStatuses\Schemas\TicketStatusForm;
use Laraplate\SAO\Filament\Resources\TicketStatuses\Tables\TicketStatusesTable;
use Laraplate\SAO\Models\TicketStatus;
use Override;
use UnitEnum;

final class TicketStatusResource extends Resource
{
    use HasTranslatedResourceLabels;

    protected static ?string $model = TicketStatus::class;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.ticketing';

    #[Override]
    protected static ?int $navigationSort = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'sao/ticket-statuses';
    }

    public static function form(Schema $schema): Schema
    {
        return TicketStatusForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TicketStatusesTable::configure($table);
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
            'index' => ListTicketStatuses::route('/'),
            'create' => CreateTicketStatus::route('/create'),
            'edit' => EditTicketStatus::route('/{record}/edit'),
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
