<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Environments\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\Environments\EnvironmentResource;
use Override;

final class CreateEnvironment extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = EnvironmentResource::class;
}
