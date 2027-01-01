<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\RelationManagers\MediaRelationManager;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\CreateTicket;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\EditTicket;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\ListTickets;
use Laraplate\SAO\Filament\Resources\Tickets\Pages\ViewTicket;
use Laraplate\SAO\Filament\Resources\Tickets\RelationManagers\RelationsRelationManager;
use Laraplate\SAO\Filament\Resources\Tickets\Schemas\TicketForm;
use Laraplate\SAO\Filament\Resources\Tickets\Schemas\TicketInfolist;
use Laraplate\SAO\Filament\Resources\Tickets\Tables\TicketsTable;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Services\TicketQueryService;
use Override;
use UnitEnum;

final class TicketResource extends Resource
{
    use HasTranslatedResourceLabels;

    protected static ?string $model = Ticket::class;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.ticketing';

    #[Override]
    protected static ?int $navigationSort = 20;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'key';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'sao/tickets';
    }

    /**
     * Reads go through the ACL-aware service, never raw Eloquent: Core's ACL
     * filtering is not automatic at the Eloquent level, so a raw query would
     * bypass row-level visibility silently.
     *
     * @return Builder<Ticket>
     */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return app(TicketQueryService::class)->visible();
    }

    public static function form(Schema $schema): Schema
    {
        return TicketForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return TicketInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TicketsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RelationsRelationManager::class,
            MediaRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'create' => CreateTicket::route('/create'),
            'view' => ViewTicket::route('/{record}'),
            'edit' => EditTicket::route('/{record}/edit'),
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
