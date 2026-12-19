<?php

declare(strict_types=1);

use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Tests\Support\Conformance\IssuesConformance;
use Laraplate\SAO\Tests\Support\Conformance\ReleasesConformance;
use Laraplate\SAO\Tests\Support\Drivers\InMemoryDriver;

function inMemoryContext(): BindingContext
{
    return new BindingContext(new ConnectionContext(baseUrl: null, credentials: ['token' => 'x']));
}

test('the in-memory reference driver passes the issues conformance battery', function (): void {
    IssuesConformance::assert(new InMemoryDriver, inMemoryContext(), overHttp: false);
});

test('the in-memory reference driver passes the releases conformance battery', function (): void {
    ReleasesConformance::assert(new InMemoryDriver, inMemoryContext());
});

test('the reference driver is resolvable through the registry by capability', function (): void {
    $registry = new DriverRegistry;
    $registry->register(new InMemoryDriver);

    expect($registry->get('in-memory')->key())->toBe('in-memory')
        ->and($registry->withCapability(Capability::Issues))->toHaveCount(1)
        ->and($registry->withCapability(Capability::Releases))->toHaveCount(1);
});
