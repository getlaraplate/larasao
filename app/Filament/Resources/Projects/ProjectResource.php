<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Projects;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\SAO\Filament\Resources\Projects\Pages\CreateProject;
use Laraplate\SAO\Filament\Resources\Projects\Pages\EditProject;
use Laraplate\SAO\Filament\Resources\Projects\Pages\ListProjects;
use Laraplate\SAO\Filament\Resources\Projects\RelationManagers\BindingsRelationManager;
use Laraplate\SAO\Filament\Resources\Projects\Schemas\ProjectForm;
use Laraplate\SAO\Filament\Resources\Projects\Tables\ProjectsTable;
use Laraplate\SAO\Models\Project;
use Override;
use UnitEnum;

final class ProjectResource extends Resource
{
    use HasTranslatedResourceLabels;

    protected static ?string $model = Project::class;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.delivery';

    #[Override]
    protected static ?int $navigationSort = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getSlug(?Panel $panel = null): string
    {
        return 'sao/projects';
    }

    public static function form(Schema $schema): Schema
    {
        return ProjectForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProjectsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            BindingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProjects::route('/'),
            'create' => CreateProject::route('/create'),
            'edit' => EditProject::route('/{record}/edit'),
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
