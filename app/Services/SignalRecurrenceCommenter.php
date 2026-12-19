<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketComment;

/**
 * Tells the ticket of a signal that the error came back: one system comment per cooldown, summing up the
 * occurrences recorded since the previous such comment (or since the ticket was created).
 *
 * It runs inside the ingest transaction, under the lock on the signal row, so two concurrent occurrences of
 * one signal cannot both pass the cooldown. Its only effects are database rows on the ticket comment's own
 * connection (the comment and the version rows Core writes for it, no notification, broadcast, job or
 * tracker sync), so a rolled back or retried ingest leaves nothing behind and the comment is decided again
 * from scratch. The cooldown is measured against `now()`, not the occurrence time: replaying many old events
 * of one signal posts at most one comment.
 */
final readonly class SignalRecurrenceCommenter
{
    private const int MAX_LISTED = 10;

    /**
     * The source key of the comments about one signal; the cooldown is read back from it.
     */
    public static function sourceKey(Signal $signal): string
    {
        return 'signal-recurrence:' . $signal->id;
    }

    /**
     * @param  Signal  $signal  The signal the occurrence was just recorded on.
     * @param  SignalOccurrence  $occurrence  The occurrence that was just created.
     * @return TicketComment|null The comment posted, or null when none is due.
     */
    public function afterOccurrence(Signal $signal, SignalOccurrence $occurrence): ?TicketComment
    {
        if (! (bool) config('sao.signals.recurrence_comment.enabled', true) || $signal->ticket_id === null) {
            return null;
        }

        $ticket = Ticket::query()->with('status')->find($signal->ticket_id);

        if (! $ticket instanceof Ticket || ($ticket->status?->category->isTerminal() ?? false)) {
            return null;
        }

        $sourceKey = self::sourceKey($signal);
        $previous = $ticket->comments()
            ->where('source_key', $sourceKey)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($previous instanceof TicketComment && $previous->created_at->greaterThan(now()->subMinutes($this->cooldownMinutes()))) {
            return null;
        }

        $span = SignalOccurrence::query()
            ->where('signal_id', $signal->id)
            ->where('id', '<=', $occurrence->id)
            ->where(
                'created_at',
                $previous instanceof TicketComment ? '>' : '>=',
                $previous instanceof TicketComment ? $previous->created_at : $ticket->created_at,
            );

        $totals = (clone $span)->toBase()->selectRaw(
            'count(*) as span_count, min(' . $this->wrapped($span, 'occurred_at') . ') as span_first, max(' . $this->wrapped($span, 'occurred_at') . ') as span_last',
        )->first();

        $count = (int) ($totals->span_count ?? 0);

        if ($count === 0) {
            return null;
        }

        return TicketComment::postFor(
            $ticket,
            $this->body(
                $count,
                $this->parsed($totals->span_first ?? null),
                $this->parsed($totals->span_last ?? null),
                $this->distinctValues($span, 'environment'),
                $this->distinctValues($span, 'affected_version'),
                $previous instanceof TicketComment,
            ),
            ChangeContext::forAutomation($sourceKey),
        );
    }

    /**
     * The read site clamps the setting so that 0 never means a comment on every occurrence.
     */
    private function cooldownMinutes(): int
    {
        $minutes = config('sao.signals.recurrence_comment.cooldown_minutes', 60);

        return max(1, is_numeric($minutes) ? (int) $minutes : 60);
    }

    /**
     * @param  list<string>  $environments
     * @param  list<string>  $versions
     */
    private function body(int $count, ?CarbonInterface $first, ?CarbonInterface $last, array $environments, array $versions, bool $sincePreviousComment): string
    {
        return implode("\n", [
            sprintf(
                'This error recurred %d %s since %s.',
                $count,
                $count === 1 ? 'time' : 'times',
                $sincePreviousComment ? 'the previous recurrence comment' : 'the ticket was created',
            ),
            'First occurrence in this span: ' . $this->formatted($first),
            'Last occurrence in this span: ' . $this->formatted($last),
            'Environments: ' . $this->listed($environments),
            'Versions: ' . $this->listed($versions),
        ]);
    }

    /**
     * Up to {@see MAX_LISTED} distinct non-empty values of a column over the span, sorted, read by the database.
     *
     * @param  Builder<SignalOccurrence>  $span
     * @return list<string>
     */
    private function distinctValues(Builder $span, string $column): array
    {
        return (clone $span)->toBase()
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->limit(self::MAX_LISTED)
            ->pluck($column)
            ->map(static fn (mixed $value): string => (string) $value)
            ->values()
            ->all();
    }

    /**
     * @param  Builder<SignalOccurrence>  $span
     */
    private function wrapped(Builder $span, string $column): string
    {
        return $span->getQuery()->getGrammar()->wrap($column);
    }

    private function parsed(mixed $value): ?CarbonInterface
    {
        return is_string($value) && $value !== '' ? Date::parse($value) : null;
    }

    private function formatted(?CarbonInterface $time): string
    {
        return $time?->copy()->utc()->format('Y-m-d H:i:s') . ' UTC';
    }

    /**
     * @param  list<string>  $values
     */
    private function listed(array $values): string
    {
        return $values === [] ? 'none recorded' : implode(', ', $values);
    }
}
