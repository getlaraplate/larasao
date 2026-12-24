<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Releases\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\SAO\Filament\Resources\Releases\ReleaseResource;
use Override;

final class ListReleases extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = ReleaseResource::class;
}
