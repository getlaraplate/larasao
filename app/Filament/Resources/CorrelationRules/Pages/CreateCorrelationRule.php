<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\CorrelationRules\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\CorrelationRules\CorrelationRuleResource;
use Override;

final class CreateCorrelationRule extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = CorrelationRuleResource::class;
}
