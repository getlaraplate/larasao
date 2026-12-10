<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;
use Modules\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Modules\Core\ApplicationContent\Data\ApplicationContentQuery;
use Modules\Core\Casts\ActionEnum;
use Modules\Core\Search\Contracts\ISearchEngine;
use Modules\Core\Search\DTOs\AdvancedSearchResult;
use Modules\Core\Search\Services\AdvancedSearchService;
use Modules\Core\Search\Services\EnsembleSearchService;
use Modules\Core\Search\Services\FallbackSearchPlanner;
use Modules\Core\Search\Services\SimpleQueryIntentParser;
use Modules\Core\Services\Crud\QueryBuilder;
use Modules\Core\Support\PermissionName;
use Modules\Core\Tests\Stubs\Search\FixedSearchStrategyResolver;
use Modules\SAO\ApplicationContent\SaoApplicationContentRetrievalProvider;
use Modules\SAO\ApplicationContent\SaoTicketEvidenceProjector;
use Modules\SAO\Models\Project;
use Modules\SAO\Models\Ticket;
use Modules\SAO\Services\TicketQueryService;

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
