<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\OwnershipSuggestions\Pages;

use Filament\Resources\Pages\ViewRecord;
use Laraplate\SAO\Filament\Resources\OwnershipSuggestions\OwnershipSuggestionResource;
use Override;

final class ViewOwnershipSuggestion extends ViewRecord
{
    #[Override]
    protected static string $resource = OwnershipSuggestionResource::class;
}
