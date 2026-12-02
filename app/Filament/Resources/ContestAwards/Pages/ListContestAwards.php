<?php

declare(strict_types=1);

namespace App\Filament\Resources\ContestAwards\Pages;

use App\Filament\Resources\ContestAwards\ContestAwardResource;
use Filament\Resources\Pages\ListRecords;

class ListContestAwards extends ListRecords
{
    protected static string $resource = ContestAwardResource::class;
}
