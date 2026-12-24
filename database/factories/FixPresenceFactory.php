<?php

declare(strict_types=1);

namespace Laraplate\SAO\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\FixPresence;

/**
 * @extends Factory<FixPresence>
 */
final class FixPresenceFactory extends Factory
{
    /**
     * @var class-string<FixPresence>
     */
    protected $model = FixPresence::class;

    /**
     * @return array<model-property<FixPresence>, mixed>
     */
    public function definition(): array
    {
        return [
            'change_ref_id' => ChangeRef::factory(),
            'environment_id' => Environment::factory(),
            'deployed_commit' => $this->faker->regexify('[0-9a-f]{40}'),
            'contained' => true,
            'checked_at' => now(),
        ];
    }

    public function unknown(): self
    {
        return $this->state(fn (): array => [
            'contained' => null,
        ]);
    }
}
