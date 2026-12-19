<?php

declare(strict_types=1);

namespace Laraplate\SAO\Data;

use Illuminate\Support\Collection;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;

/**
 * One column of the ticket board: a status and the visible tickets sitting in
 * it. A column with no ticket is still a column, so the board shows the whole
 * process, not only the parts currently in use. `tickets` is bounded by
 * `sao.board.max_cards_per_column`; `total` is how many visible tickets the
 * status really holds, so the board can say "N more" instead of cutting silently.
 */
final readonly class BoardColumn
{
    /**
     * @param  Collection<int, Ticket>  $tickets
     */
    public function __construct(
        public TicketStatus $status,
        public Collection $tickets,
        public int $total,
    ) {}

    public function hiddenCount(): int
    {
        return max(0, $this->total - $this->tickets->count());
    }
}
