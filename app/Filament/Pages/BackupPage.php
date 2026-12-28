<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Features\Feature;
use App\Domain\System\BackupService;
use App\Domain\System\OffsiteBackup;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Backup del database — SOLO super_admin. */
class BackupPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Sistema';

    protected static ?string $navigationLabel = 'Backup';

    protected static ?string $title = 'Backup del database';

    protected static ?string $slug = 'backup';

    protected static ?int $navigationSort = 95;

    protected string $view = 'filament.pages.backup';

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() === true && Feature::enabled('backoffice.page.backup');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('Crea backup ora')->icon('heroicon-o-arrow-down-on-square')->requiresConfirmation()
                ->modalDescription('Crea una copia completa del database. Le ultime 14 copie restano sul server.')
                ->action(function (BackupService $backup): void {
                    try {
                        $r = $backup->create('manuale');
                        Notification::make()->title('Backup creato')->body($r['name'])->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Backup non riuscito')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
            Action::make('offsite')->label('Invia copia esterna ora')->icon('heroicon-o-cloud-arrow-up')->color('gray')->requiresConfirmation()
                ->visible(fn (OffsiteBackup $offsite): bool => $offsite->configured())
                ->modalDescription('Crea un backup del database e lo invia, cifrato, allo spazio esterno insieme ai documenti. Può durare qualche minuto: non chiudere la pagina.')
                ->action(function (BackupService $backup, OffsiteBackup $offsite): void {
                    set_time_limit(0);
                    try {
                        $offsite->sendDatabase($backup->create('manuale, copia esterna')['name']);
                        $offsite->sendDocuments();
                        Notification::make()->title('Copia esterna inviata')->body('Database e documenti sono al sicuro fuori dal server.')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Copia esterna non riuscita')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $offsite = app(OffsiteBackup::class);

        return [
            'backups' => app(BackupService::class)->list(),
            'missing' => $offsite->missing(),
            'offsite' => array_map(fn (string $kind): array => ['at' => $offsite->lastSent($kind), 'error' => $offsite->pendingError($kind)], [
                'Database (ogni notte)' => OffsiteBackup::DATABASE, 'Documenti (ogni domenica)' => OffsiteBackup::DOCUMENTS,
            ]),
        ];
    }
}
