<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Projects\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\Projects\ProjectResource;
use Override;

final class CreateProject extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ProjectResource::class;
}
