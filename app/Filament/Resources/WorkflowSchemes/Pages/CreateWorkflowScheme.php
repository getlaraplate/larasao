<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\WorkflowSchemes\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\WorkflowSchemes\WorkflowSchemeResource;
use Override;

final class CreateWorkflowScheme extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = WorkflowSchemeResource::class;
}
