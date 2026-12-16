<?php

declare(strict_types=1);

namespace App\Filament\Resources\LamessPointRequests\Pages;

use App\Filament\Pages\Base\SuperadminListRecords;
use App\Filament\Resources\LamessPointRequests\LamessPointRequestResource;

class ListLamessPointRequests extends SuperadminListRecords
{
    protected static string $resource = LamessPointRequestResource::class;
}
