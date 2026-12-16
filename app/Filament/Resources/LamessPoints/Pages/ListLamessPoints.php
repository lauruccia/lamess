<?php

declare(strict_types=1);

namespace App\Filament\Resources\LamessPoints\Pages;

use App\Filament\Pages\Base\SuperadminListRecords;
use App\Filament\Resources\LamessPoints\LamessPointResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;

class ListLamessPoints extends SuperadminListRecords
{
    protected static string $resource = LamessPointResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('public')->label('Vedi la mappa sul sito')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')->url('/lamess-point', shouldOpenInNewTab: true),
            CreateAction::make()->label('Nuovo Lamèss Point'),
        ];
    }
}
