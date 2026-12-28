<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\System\BackupService;
use App\Domain\System\OffsiteBackup;
use Illuminate\Console\Command;

final class LamessBackup extends Command
{
    protected $signature = 'lamess:backup {--documenti : Invia fuori dal server i documenti (contratti, KYC, fatture, foto) invece del database}';

    protected $description = 'Crea una copia di sicurezza del database (le ultime 14 restano in storage/app/private/backups) e ne invia una cifrata fuori dal server, se configurata';

    public function handle(BackupService $backup, OffsiteBackup $offsite): int
    {
        if ($this->option('documenti')) {
            return $offsite->configured() ? $this->copyOffsite(fn () => $offsite->sendDocuments()) : self::SUCCESS;
        }
        try {
            $r = $backup->create('automatico');
        } catch (\Throwable $e) {
            $this->error('Backup non riuscito: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Backup creato: {$r['name']} (".number_format($r['size'] / 1024, 0, ',', '.').' KB)');

        return $offsite->configured() ? $this->copyOffsite(fn () => $offsite->sendDatabase($r['name'])) : self::SUCCESS;
    }

    private function copyOffsite(\Closure $send): int
    {
        try {
            $send();
        } catch (\Throwable $e) {
            $this->error('Copia esterna non riuscita: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info('Copia esterna inviata.');

        return self::SUCCESS;
    }
}
