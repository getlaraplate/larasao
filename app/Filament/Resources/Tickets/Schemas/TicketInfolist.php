<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Schema;
use Laraplate\Core\Models\User;
use Laraplate\SAO\Data\TimelineEntry;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Services\FixStatusResolver;
use Laraplate\SAO\Services\TicketTimelineService;

final class TicketInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.name')
                    ->label(__('sao.fields.project')),
                TextEntry::make('number')
                    ->numeric(),
                TextEntry::make('key'),
                TextEntry::make('type.name')
                    ->label(__('sao.fields.type')),
                TextEntry::make('status.name')
                    ->label(__('sao.fields.status'))
                    ->badge(),
                TextEntry::make('priority')
                    ->badge(),
                TextEntry::make('title'),
                TextEntry::make('description')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('reporter.name')
                    ->label(__('sao.fields.reporter'))
                    ->placeholder('-'),
                TextEntry::make('assignee.name')
                    ->label(__('sao.fields.assignee'))
                    ->placeholder('-'),
                TextEntry::make('created_at')
                    ->dateTime(),
                TextEntry::make('updated_at')
                    ->dateTime(),
                TextEntry::make('deleted_at')
                    ->dateTime()
                    ->visible(fn (Ticket $record): bool => $record->trashed()),
                TextEntry::make('contained_environments')
                    ->label(__('sao.fields.contained_environments'))
                    ->state(static fn (Ticket $record): array => resolve(FixStatusResolver::class)->forTicket($record)->contained_environments)
                    ->badge()
                    ->color('success')
                    ->placeholder('-'),
                TextEntry::make('not_contained_environments')
                    ->label(__('sao.fields.not_contained_environments'))
                    ->state(static fn (Ticket $record): array => resolve(FixStatusResolver::class)->forTicket($record)->not_contained_environments)
                    ->badge()
                    ->color('danger')
                    ->placeholder('-'),
                ViewEntry::make('timeline')
                    ->view('sao::filament.tickets.timeline')
                    ->state(static fn (Ticket $record): array => self::timeline($record))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The ticket's history, read-only: the backoffice shows what happened for support and
     * maintenance, while working the ticket (commenting) belongs to the SAO application.
     *
     * @return list<array{occurred_at: string, kind: string, who: string, body: ?string, fields: list<string>}>
     */
    private static function timeline(Ticket $ticket): array
    {
        $entries = resolve(TicketTimelineService::class)->for($ticket);
        $authors = User::query()
            ->whereKey($entries->map(static fn (TimelineEntry $entry): ?int => $entry->authorId())->filter()->unique()->all())
            ->get(['id', 'name'])
            ->mapWithKeys(static fn (User $user): array => [$user->id => $user->name]);

        return array_values($entries->map(static fn (TimelineEntry $entry): array => [
            'occurred_at' => $entry->occurredAt()->toDateTimeString(),
            'kind' => $entry->kind(),
            'who' => $entry->authorId() !== null
                ? ($authors[$entry->authorId()] ?? '#' . $entry->authorId())
                : ($entry->sourceKey() ?? 'system'),
            'body' => $entry->body(),
            'fields' => array_keys($entry->changes()),
        ])->all());
    }
}
