<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\ClosureAudits;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\SAO\Filament\Resources\ClosureAudits\Pages\ListClosureAudits;
use Laraplate\SAO\Filament\Resources\ClosureAudits\Pages\ViewClosureAudit;
use Laraplate\SAO\Filament\Resources\ClosureAudits\Schemas\ClosureAuditInfolist;
use Laraplate\SAO\Filament\Resources\ClosureAudits\Tables\ClosureAuditsTable;
use Laraplate\SAO\Models\ClosureAudit;
use Override;
use UnitEnum;

/**
 * A read-only surface: closure audits are written by the closure engine, never
 * by hand. The resource offers a list and a view only — no create, no edit —
 * so the "closed because / returned after" record stays an honest trail.
 */
final class ClosureAuditResource extends Resource
{
    use HasTranslatedResourceLabels;

    protected static ?string $model = ClosureAudit::class;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.governance';

    #[Override]
    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $recordTitleAttribute = 'id';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'sao/closure-audits';
    }

    public static function infolist(Schema $schema): Schema
    {
        return ClosureAuditInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ClosureAuditsTable::configure($table);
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
            'index' => ListClosureAudits::route('/'),
            'view' => ViewClosureAudit::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
