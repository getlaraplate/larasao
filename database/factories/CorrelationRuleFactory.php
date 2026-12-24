<?php

declare(strict_types=1);

namespace Laraplate\SAO\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\SAO\Enums\CorrelationTarget;
use Laraplate\SAO\Enums\MatchType;
use Laraplate\SAO\Models\CorrelationRule;
use Laraplate\SAO\Models\Project;

/**
 * @extends Factory<CorrelationRule>
 */
final class CorrelationRuleFactory extends Factory
{
    /**
     * @var class-string<CorrelationRule>
     */
    protected $model = CorrelationRule::class;

    /**
     * @return array<model-property<CorrelationRule>, mixed>
     */
    public function definition(): array
    {
        return [
            'priority' => 100,
            'is_active' => true,
            'target' => CorrelationTarget::ServerHost,
            'match' => MatchType::Exact,
            'pattern' => $this->faker->unique()->domainName(),
            'project_id' => Project::factory(),
        ];
    }
}
