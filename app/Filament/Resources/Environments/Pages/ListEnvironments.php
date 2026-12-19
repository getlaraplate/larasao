<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Environments\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\SAO\Filament\Resources\Environments\EnvironmentResource;
use Override;

final class ListEnvironments extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = EnvironmentResource::class;
}
