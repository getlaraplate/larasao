<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\CorrelationRules\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\SAO\Filament\Resources\CorrelationRules\CorrelationRuleResource;
use Override;

final class ListCorrelationRules extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = CorrelationRuleResource::class;
}
