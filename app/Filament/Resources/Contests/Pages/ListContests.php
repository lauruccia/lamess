<?php

declare(strict_types=1);

namespace App\Filament\Resources\Contests\Pages;

use App\Filament\Pages\Base\SuperadminListRecords;
use App\Filament\Resources\Contests\ContestResource;
use Filament\Actions\CreateAction;

class ListContests extends SuperadminListRecords
{
    protected static string $resource = ContestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuovo contest')];
    }
}
