<?php

declare(strict_types=1);

namespace Laraplate\SAO\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\SAO\Enums\TicketReleaseState;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketRelease;

/**
 * @extends Factory<TicketRelease>
 */
final class TicketReleaseFactory extends Factory
{
    /**
     * @var class-string<TicketRelease>
     */
    protected $model = TicketRelease::class;

    /**
     * @return array<model-property<TicketRelease>, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'release_id' => Release::factory(),
            'state' => TicketReleaseState::Promised,
        ];
    }

    public function shipped(): self
    {
        return $this->state(fn (): array => [
            'state' => TicketReleaseState::Shipped,
        ]);
    }
}
