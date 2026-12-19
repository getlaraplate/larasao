<?php

declare(strict_types=1);

use Laraplate\Core\ApplicationContent\Contracts\ProvidesPermissionModel;
use Laraplate\Core\Support\PermissionName;
use Laraplate\SAO\ApplicationContent\SaoApplicationContentRetrievalProvider;
use Laraplate\SAO\ApplicationContent\SaoTicketEvidenceProjector;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Tests\TestCase;

uses(TestCase::class);

it('declares the Ticket model so retrieval is gated on the real table permission', function (): void {
    $provider = new SaoApplicationContentRetrievalProvider(
        app(Laraplate\Core\Search\Services\AdvancedSearchService::class),
        app(Laraplate\SAO\Services\TicketQueryService::class),
        app(Laraplate\Core\Services\Crud\QueryBuilder::class),
        new SaoTicketEvidenceProjector,
    );

    expect($provider)->toBeInstanceOf(ProvidesPermissionModel::class)
        ->and($provider->permissionModel())->toBe(Ticket::class)
        ->and(PermissionName::forClass(Ticket::class, 'select'))->toBe('default.sao_tickets.select');
});
