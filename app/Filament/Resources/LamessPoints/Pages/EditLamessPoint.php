<?php

declare(strict_types=1);

namespace App\Filament\Resources\LamessPoints\Pages;

use App\Domain\Audit\AuditLog;
use App\Filament\Pages\Base\StyledEditPage;
use App\Filament\Resources\LamessPoints\LamessPointResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditLamessPoint extends EditRecord
{
    use StyledEditPage;

    protected static string $resource = LamessPointResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return LamessPointResource::withCoordinates($data, $this->record);
    }

    protected function afterSave(): void
    {
        AuditLog::record('lamess_point.update', "Lamèss Point «{$this->record->name}» modificato", $this->record);
    }

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->after(fn () => AuditLog::record('lamess_point.delete', "Lamèss Point «{$this->record->name}» eliminato"))];
    }
}
