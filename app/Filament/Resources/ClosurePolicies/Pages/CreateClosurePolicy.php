<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\ClosurePolicies\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\ClosurePolicies\ClosurePolicyResource;
use Override;

final class CreateClosurePolicy extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ClosurePolicyResource::class;
}
