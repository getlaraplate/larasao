<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\SAO\Enums\TicketPriority;

final class TicketForm
{
    use HasForm;

    public static function configure(Schema $schema): Schema
    {
        return self::configureForm($schema
            ->components([
                Select::make('project_id')
                    ->relationship('project', 'name')
                    ->required(),
                TextInput::make('number')
                    ->required()
                    ->numeric(),
                TextInput::make('key')
                    ->required(),
                TextInput::make('ticket_type_id')
                    ->required()
                    ->numeric(),
                TextInput::make('ticket_status_id')
                    ->required()
                    ->numeric(),
                Select::make('priority')
                    ->options(TicketPriority::class)
                    ->default('normal')
                    ->required(),
                TextInput::make('title')
                    ->required(),
                Textarea::make('description')
                    ->columnSpanFull(),
                DateTimePicker::make('due_at')
                    ->seconds(false),
                Select::make('reporter_id')
                    ->relationship('reporter', 'name')
                    ->searchable(),
                Select::make('assignee_id')
                    ->relationship('assignee', 'name')
                    ->searchable(),
                Select::make('labels')
                    ->relationship('labels', 'name')
                    ->multiple()
                    ->preload()
                    ->searchable(),
                Select::make('watchers')
                    ->relationship('watchers', 'name')
                    ->multiple()
                    ->preload()
                    ->searchable()
                    ->helperText(__('sao.help.watchers')),
                SpatieMediaLibraryFileUpload::make('attachments')
                    ->collection('attachments')
                    ->multiple()
                    ->reorderable()
                    ->downloadable()
                    ->columnSpanFull(),
            ]));
    }
}
