<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Services\NonEmptyColumn;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // An environment with a commit queues a fix presence check when it is saved.
    Queue::fake();

    $project = Project::factory()->create();

    foreach (['production' => 'abc123', 'staging' => '', 'qa' => null] as $name => $commit) {
        Environment::factory()->create(['project_id' => $project->getKey(), 'name' => $name, 'current_commit' => $commit]);
    }
});

it('keeps only the rows with a non-empty value, on an Eloquent query and on its base query', function (): void {
    $eloquent = NonEmptyColumn::filter(Environment::query(), 'current_commit')->pluck('name')->all();
    $base = NonEmptyColumn::filter(Environment::query()->toBase(), 'current_commit')->pluck('name')->all();

    expect($eloquent)->toBe(['production'])
        ->and($base)->toBe(['production']);
});

it('compares with the empty string only where the engine keeps it apart from NULL', function (): void {
    $sql = NonEmptyColumn::filter(Environment::query(), 'current_commit')->toSql();
    $oracle = Environment::query()->getConnection()->getDriverName() === 'oracle';

    expect($sql)->toContain('is not null');

    $oracle
        ? expect($sql)->not->toContain('!=')
        : expect($sql)->toContain('!=');
});
