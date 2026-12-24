<?php

declare(strict_types=1);

namespace Laraplate\SAO\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\Core\Models\User;
use Laraplate\SAO\Enums\OwnershipRule;
use Laraplate\SAO\Models\OwnershipSuggestion;
use Laraplate\SAO\Models\Ticket;

/**
 * @extends Factory<OwnershipSuggestion>
 */
final class OwnershipSuggestionFactory extends Factory
{
    /**
     * @var class-string<OwnershipSuggestion>
     */
    protected $model = OwnershipSuggestion::class;

    /**
     * @return array<model-property<OwnershipSuggestion>, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'suggested_user_id' => User::factory(),
            'rule' => OwnershipRule::Codeowners,
            'score' => 1.0,
            'evidence' => ['paths' => ['app/Example.php']],
        ];
    }
}
