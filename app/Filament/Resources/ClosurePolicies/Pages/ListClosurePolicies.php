<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\ClosurePolicies\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\ClosurePolicyResource;
use Override;

final class ListClosurePolicies extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = ClosurePolicyResource::class;
}
