<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\ClosurePolicies;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\Pages\CreateClosurePolicy;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\Pages\EditClosurePolicy;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\Pages\ListClosurePolicies;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\Schemas\ClosurePolicyForm;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\Tables\ClosurePoliciesTable;
use Laraplate\SAO\Models\ClosurePolicy;
use Override;
use UnitEnum;

final class ClosurePolicyResource extends Resource
{
    use HasTranslatedResourceLabels;

    protected static ?string $model = ClosurePolicy::class;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.governance';

    #[Override]
    protected static ?int $navigationSort = 20;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'sao/closure-policies';
    }

    public static function form(Schema $schema): Schema
    {
        return ClosurePolicyForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ClosurePoliciesTable::configure($table);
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
            'index' => ListClosurePolicies::route('/'),
            'create' => CreateClosurePolicy::route('/create'),
            'edit' => EditClosurePolicy::route('/{record}/edit'),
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
