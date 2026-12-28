<?php

declare(strict_types=1);

namespace App\Domain\System;

use App\Domain\Access\Roles;
use App\Domain\Audit\AuditLog;
use App\Models\AuditEntry;
use App\Models\User;
use App\Notifications\OffsiteBackupFailed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Copia del backup FUORI dal server, cifrata (ZIP con AES-256: si apre con 7-Zip e la password LAMESS_BACKUP_PASSWORD).
 * Ogni notte il database; la domenica anche i documenti (contratti, KYC, fatture, foto), che non stanno nel database.
 * L'esito resta nel log di audit, perché la cache si svuota a ogni deploy.
 */
final class OffsiteBackup
{
    public const SENT = 'backup.offsite';

    public const FAILED = 'backup.offsite_failed';

    public const DATABASE = 'database';

    public const DOCUMENTS = 'documenti';

    public const MIN_PASSWORD = 16;

    private const SKIP_DIRS = [BackupService::DIR, 'livewire-tmp'];

    /** @return list<string> che cosa manca nel file .env; vuoto = copia esterna pronta */
    public function missing(): array
    {
        $c = (array) config('lamess.offsite_backup');
        $missing = [];
        foreach (['endpoint' => 'LAMESS_BACKUP_ENDPOINT', 'bucket' => 'LAMESS_BACKUP_BUCKET', 'key_id' => 'LAMESS_BACKUP_KEY_ID', 'key_secret' => 'LAMESS_BACKUP_KEY_SECRET'] as $k => $env) {
            if (blank($c[$k] ?? null)) {
                $missing[] = $env;
            }
        }
        if (mb_strlen((string) ($c['password'] ?? '')) < self::MIN_PASSWORD) {
            $missing[] = 'LAMESS_BACKUP_PASSWORD (almeno '.self::MIN_PASSWORD.' caratteri)';
        }

        return $missing;
    }

    public function configured(): bool
    {
        return $this->missing() === [];
    }

    /** Cifra e invia un backup del database già creato da {@see BackupService}. */
    public function sendDatabase(string $backupName): void
    {
        $this->send(self::DATABASE, pathinfo($backupName, PATHINFO_FILENAME).'.zip', [Storage::path(BackupService::DIR.'/'.$backupName) => $backupName]);
    }

    /** Cifra e invia i documenti salvati dal portale (tutto lo spazio privato tranne backup e file temporanei). */
    public function sendDocuments(): void
    {
        $files = [];
        foreach (Storage::allFiles() as $f) {
            if (! in_array(explode('/', $f)[0], self::SKIP_DIRS, true) && basename($f) !== '.gitignore') {
                $files[Storage::path($f)] = $f;
            }
        }
        if ($files !== []) {
            $this->send(self::DOCUMENTS, 'documenti-'.now('Europe/Rome')->format('Ymd-His').'.zip', $files);
        }
    }

    public function lastSent(string $kind): ?CarbonImmutable
    {
        return $this->lastAt(self::SENT, $kind);
    }

    /** Ultimo errore, solo se dopo non c'è stato un invio riuscito dello stesso tipo. */
    public function pendingError(string $kind): ?string
    {
        $failed = AuditEntry::where('action', self::FAILED)->where('changes', 'like', '%"tipo":"'.$kind.'"%')->latest('id')->first();
        $sent = AuditEntry::where('action', self::SENT)->where('changes', 'like', '%"tipo":"'.$kind.'"%')->max('id');

        return $failed !== null && $failed->id > (int) $sent ? (string) $failed->description : null;
    }

    private function lastAt(string $action, string $kind): ?CarbonImmutable
    {
        $at = AuditEntry::where('action', $action)->where('changes', 'like', '%"tipo":"'.$kind.'"%')->latest('id')->value('occurred_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at)->setTimezone('Europe/Rome');
    }

    /** @param array<string, string> $files percorso sul disco => nome nell'archivio */
    private function send(string $kind, string $name, array $files): void
    {
        $tmp = null;
        try {
            if (! $this->configured()) {
                throw new RuntimeException('Copia esterna non configurata: manca '.implode(', ', $this->missing()).'.');
            }
            Storage::makeDirectory(BackupService::DIR);
            $tmp = Storage::path(BackupService::DIR.'/tmp-'.bin2hex(random_bytes(6)).'.zip');
            $this->encrypt($tmp, $files);
            $c = (array) config('lamess.offsite_backup');
            (new ObjectStorageClient((string) $c['endpoint'], (string) $c['bucket'], (string) $c['key_id'], (string) $c['key_secret']))->put($kind.'/'.$name, $tmp);
            AuditLog::record(self::SENT, "Copia esterna del backup inviata: {$kind}/{$name}", null, ['tipo' => $kind, 'file' => $name, 'byte' => (int) filesize($tmp)]);
        } catch (Throwable $e) {
            Log::error('Copia esterna del backup non riuscita', ['tipo' => $kind, 'errore' => $e->getMessage()]);
            AuditLog::record(self::FAILED, "Copia esterna del backup non riuscita ({$kind}): {$e->getMessage()}", null, ['tipo' => $kind]);
            $this->warnSuperAdmins($kind, $e->getMessage());
            throw $e;
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /** @param array<string, string> $files */
    private function encrypt(string $target, array $files): void
    {
        if (! class_exists(ZipArchive::class) || ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
            throw new RuntimeException('Il PHP del server non sa creare archivi cifrati: attiva l\'estensione «zip» in cPanel → Select PHP Version.');
        }
        $zip = new ZipArchive;
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Impossibile creare l\'archivio cifrato: controlla lo spazio libero sul server.');
        }
        $password = (string) config('lamess.offsite_backup.password');
        foreach ($files as $path => $name) {
            if (! $zip->addFile($path, $name) || ! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
                $zip->unchangeAll();
                $zip->close();
                throw new RuntimeException("Impossibile cifrare «{$name}».");
            }
        }
        if (! @$zip->close()) {
            throw new RuntimeException('Impossibile completare l\'archivio cifrato: controlla lo spazio libero sul server.');
        }
    }

    private function warnSuperAdmins(string $kind, string $error): void
    {
        if (! config('lamess.mail_enabled')) {
            return;
        }
        try {
            $to = User::role(Roles::SUPER_ADMIN)->whereNotNull('email')->pluck('email')->all();
            if ($to !== []) {
                Notification::route('mail', $to)->notify(new OffsiteBackupFailed($kind, $error));
            }
        } catch (Throwable $e) {
            Log::warning('Avviso di copia esterna non riuscita non inviato', ['errore' => $e->getMessage()]);
        }
    }
}
