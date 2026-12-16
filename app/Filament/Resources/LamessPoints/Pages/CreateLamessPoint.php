<?php

declare(strict_types=1);

namespace App\Filament\Resources\LamessPoints\Pages;

use App\Domain\Audit\AuditLog;
use App\Filament\Resources\LamessPoints\LamessPointResource;
use Filament\Resources\Pages\CreateRecord;

class CreateLamessPoint extends CreateRecord
{
    protected static string $resource = LamessPointResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return LamessPointResource::withCoordinates($data);
    }

    protected function afterCreate(): void
    {
        AuditLog::record('lamess_point.create', "Lamèss Point «{$this->record->name}» creato", $this->record);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->record]);
    }
}
