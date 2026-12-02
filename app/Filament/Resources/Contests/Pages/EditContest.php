<?php

declare(strict_types=1);

namespace App\Filament\Resources\Contests\Pages;

use App\Filament\Pages\Base\StyledEditPage;
use App\Filament\Resources\Contests\ContestResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditContest extends EditRecord
{
    use StyledEditPage;

    protected static string $resource = ContestResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->visible(fn () => $this->record->awards()->doesntExist())];
    }
}
