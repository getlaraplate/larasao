<?php

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Laraplate\Core\Tests\Stubs\Filament\SchemaHarnessComponent;
use Laraplate\SAO\Filament\Resources\Tickets\Schemas\TicketForm;

/**
 * @return array<int, Component>
 */
function saoBoundedSelectsFlatten(Schema $schema): array
{
    $found = [];

    foreach ($schema->getComponents(withHidden: true) as $component) {
        $found[] = $component;

        foreach ($component->getChildSchemas(withHidden: true) as $child) {
            array_push($found, ...saoBoundedSelectsFlatten($child));
        }
    }

    return $found;
}

dataset('sao bounded selects', [
    'reporter' => [TicketForm::class, 'reporter_id'],
    'assignee' => [TicketForm::class, 'assignee_id'],
]);

it('searches the relationship select instead of preloading it', function (string $form, string $name): void {
    $schema = $form::configure(Schema::make(new SchemaHarnessComponent));

    $select = collect(saoBoundedSelectsFlatten($schema))
        ->first(static fn (Component $component): bool => $component instanceof Select && $name === $component->getName());

    expect($select)->toBeInstanceOf(Select::class)
        ->and($select->isSearchable())->toBeTrue()
        ->and($select->isPreloaded())->toBeFalse();
})->with('sao bounded selects');
