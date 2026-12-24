<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\SourceProfiles\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\SAO\Models\SourceProfile;

final class SourceProfilesTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(
                    TextColumn::make('name')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('matchers')
                        ->badge()
                        ->state(static fn (SourceProfile $record): int => count($record->matchers)),
                    TextColumn::make('field_bindings')
                        ->badge()
                        ->state(static fn (SourceProfile $record): int => count($record->field_bindings)),
                );
            },
        );
    }
}
