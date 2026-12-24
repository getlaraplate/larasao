<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\DTOs\AdvancedSearchResult;
use Laraplate\Core\Search\Services\AdvancedSearchService;
use Laraplate\Core\Search\Services\EnsembleSearchService;
use Laraplate\Core\Search\Services\FallbackSearchPlanner;
use Laraplate\Core\Search\Services\SimpleQueryIntentParser;
use Laraplate\Core\Services\Crud\QueryBuilder;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Search\FixedSearchStrategyResolver;
use Laraplate\SAO\ApplicationContent\SaoApplicationContentRetrievalProvider;
use Laraplate\SAO\ApplicationContent\SaoTicketEvidenceProjector;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Services\TicketQueryService;
use Laravel\Scout\EngineManager;

uses(RefreshDatabase::class);

test('an engine that answers with no hits is an empty result, not a reason to run a like query', function (): void {
    $project = Project::factory()->create();
    Ticket::factory()->forProject($project)->create(['title' => 'Deploy runbook update']);

    $engine = Mockery::mock(ISearchEngine::class);
    $engine->shouldReceive('supportsOrchestratedSearch')->andReturnTrue();
    $engine->shouldReceive('supportsOrchestratedVectorSearch')->andReturnFalse();
    app(EngineManager::class)->extend('sao-lexical-only-on-failure', static fn () => $engine);
    config()->set('scout.driver', 'sao-lexical-only-on-failure');

    $ensemble = Mockery::mock(EnsembleSearchService::class);
    $ensemble->shouldReceive('search')->andReturn(new AdvancedSearchResult(
        hits: [],
        total: 0,
        page: 1,
        perPage: 6,
        totalPages: 0,
        meta: ['strategies' => ['keyword']],
    ));

    $provider = new SaoApplicationContentRetrievalProvider(
        new AdvancedSearchService(
            new FixedSearchStrategyResolver(planner: new FallbackSearchPlanner, intent_parser: new SimpleQueryIntentParser),
            $ensemble,
            app(),
        ),
        app(TicketQueryService::class),
        app(QueryBuilder::class),
        new SaoTicketEvidenceProjector,
    );

    $likeQueries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$likeQueries): void {
        if (str_contains(mb_strtolower($query->sql), ' like ')) {
            $likeQueries++;
        }
    });

    $result = $provider->retrieve(
        new ApplicationContentQuery('sao.tickets', 'deploy', 'en', 5),
        new ApplicationContentAuthorization(PermissionName::forClass(Ticket::class, ActionEnum::Select->value), null),
    );

    expect($result->hits)->toBe([])
        ->and($likeQueries)->toBe(0);
});
