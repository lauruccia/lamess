<?php

declare(strict_types=1);

namespace App\Filament\Resources\Contests\Pages;

use App\Filament\Resources\Contests\ContestResource;
use Filament\Resources\Pages\CreateRecord;

class CreateContest extends CreateRecord
{
    protected static string $resource = ContestResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        return $data;
    }
}
