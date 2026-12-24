<?php

declare(strict_types=1);

namespace Laraplate\SAO\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\SAO\Enums\ChangeRefRelation;
use Laraplate\SAO\Enums\ChangeRefType;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Ticket;

/**
 * @extends Factory<ChangeRef>
 */
final class ChangeRefFactory extends Factory
{
    /**
     * @var class-string<ChangeRef>
     */
    protected $model = ChangeRef::class;

    /**
     * @return array<model-property<ChangeRef>, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'type' => ChangeRefType::Commit,
            'relation' => ChangeRefRelation::Fixes,
            'identifier' => $this->faker->unique()->regexify('[0-9a-f]{40}'),
            'url' => $this->faker->url(),
            'source' => 'github',
        ];
    }
}
