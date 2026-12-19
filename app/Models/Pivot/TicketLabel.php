<?php

declare(strict_types=1);

namespace Laraplate\SAO\Models\Pivot;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Overrides\Pivot;
use Laraplate\SAO\Enums\SAOTables;
use Laraplate\SAO\Models\Label;
use Laraplate\SAO\Models\Ticket;
use Override;

/**
 * The assignment of a label to a ticket. Modelled explicitly so the moment a
 * label was attached (or last touched) is recorded and observable, rather than
 * living in an anonymous pivot row.
 *
 * @property int $id
 * @property int $ticket_id
 * @property int $label_id
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 */
final class TicketLabel extends Pivot
{
    #[Override]
    public $incrementing = true;

    #[Override]
    public $timestamps = true;

    /**
     * @var string
     */
    #[Override]
    protected $table = SAOTables::TicketLabel->value;

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function label(): BelongsTo
    {
        return $this->belongsTo(Label::class);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'ticket_id' => 'integer',
            'label_id' => 'integer',
        ];
    }
}
