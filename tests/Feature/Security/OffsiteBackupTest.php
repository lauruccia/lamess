<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\System\BackupService;
use App\Domain\System\GoLiveCheck;
use App\Domain\System\ObjectStorageClient;
use App\Domain\System\OffsiteBackup;
use App\Models\AuditEntry;
use App\Models\User;
use App\Notifications\OffsiteBackupFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/** Copia cifrata del backup fuori dal server. */
final class OffsiteBackupTest extends TestCase
{
    use RefreshDatabase;

    /** Valore finto, solo per i test. */
    private const PASSWORD = 'aaaaaaaaaaaaaaaaaaaa';

    private function configure(): void
    {
        config(['lamess.offsite_backup' => [
            'endpoint' => 'https://s3.eu-central-003.backblazeb2.com', 'bucket' => 'lamess-backup',
            'key_id' => 'CHIAVE', 'key_secret' => 'segreto', 'password' => self::PASSWORD,
        ]]);
    }

    /** @return array<string, string> contenuto dell'archivio ricevuto dallo spazio esterno */
    private function unzip(string $body, string $password): array
    {
        $file = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($file, $body);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $zip->setPassword($password);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex($i)['encryption_method']);
            $out[$zip->getNameIndex($i)] = @$zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);

        return $out;
    }

    public function test_il_database_parte_cifrato_e_si_riapre_con_la_password(): void
    {
        Storage::fake('local');
        $this->configure();
        Storage::put(BackupService::DIR.'/lamess-20261228-021500.sql.gz', 'CODICE FISCALE');
        $sent = [];
        Http::fake(function (Request $r) use (&$sent) {
            $sent[$r->url()] = $r;

            return Http::response('', 200);
        });

        app(OffsiteBackup::class)->sendDatabase('lamess-20261228-021500.sql.gz');

        $url = 'https://s3.eu-central-003.backblazeb2.com/lamess-backup/database/lamess-20261228-021500.sql.zip';
        $this->assertSame([$url], array_keys($sent));
        $this->assertSame('PUT', $sent[$url]->method());
        $this->assertStringContainsString('/eu-central-003/s3/aws4_request', $sent[$url]->header('Authorization')[0]);
        $body = $sent[$url]->body();
        $this->assertSame(hash('sha256', $body), $sent[$url]->header('x-amz-content-sha256')[0]);
        $this->assertStringNotContainsString('CODICE FISCALE', $body);
        $this->assertSame(['lamess-20261228-021500.sql.gz' => 'CODICE FISCALE'], $this->unzip($body, self::PASSWORD));
        $this->assertSame(['lamess-20261228-021500.sql.gz' => false], $this->unzip($body, 'sbagliata'));
        $this->assertNotNull(app(OffsiteBackup::class)->lastSent(OffsiteBackup::DATABASE));
        $this->assertSame(['backups/lamess-20261228-021500.sql.gz'], Storage::allFiles(), 'Resta un file temporaneo.');
    }

    public function test_i_documenti_partono_senza_i_backup_e_i_file_temporanei(): void
    {
        Storage::fake('local');
        $this->configure();
        Storage::put('kyc/a.pdf', 'carta');
        Storage::put('livewire-tmp/x', 'temporaneo');
        Storage::put(BackupService::DIR.'/lamess-20261228-021500.sql.gz', 'db');
        $body = null;
        Http::fake(function (Request $r) use (&$body) {
            $body = $r->body();

            return Http::response('', 200);
        });

        $this->artisan('lamess:backup --documenti')->assertSuccessful();

        $this->assertSame(['kyc/a.pdf' => 'carta'], $this->unzip((string) $body, self::PASSWORD));
    }

    public function test_un_invio_rifiutato_lascia_traccia_avvisa_e_non_tocca_la_copia_locale(): void
    {
        Storage::fake('local');
        Notification::fake();
        $this->configure();
        config(['lamess.mail_enabled' => true]);
        User::factory()->role('super_admin')->create();
        Storage::put(BackupService::DIR.'/lamess-20261228-021500.sql.gz', 'db');
        Http::fake(['*' => Http::response('<Error><Code>AccessDenied</Code></Error>', 403)]);

        try {
            app(OffsiteBackup::class)->sendDatabase('lamess-20261228-021500.sql.gz');
            $this->fail('Doveva fallire.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('403 AccessDenied', $e->getMessage());
        }

        $this->assertStringContainsString('AccessDenied', (string) app(OffsiteBackup::class)->pendingError(OffsiteBackup::DATABASE));
        $this->assertStringNotContainsString('segreto', (string) AuditEntry::where('action', OffsiteBackup::FAILED)->value('description'));
        Notification::assertSentOnDemand(OffsiteBackupFailed::class);
        $this->assertSame(['backups/lamess-20261228-021500.sql.gz'], Storage::allFiles());
        $this->assertSame('fail', collect(app(GoLiveCheck::class)->run())->firstWhere('label', 'Backup fuori dal server')['status']);
    }

    public function test_senza_configurazione_non_parte_nulla(): void
    {
        Http::fake();
        $this->artisan('lamess:backup --documenti')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('warn', collect(app(GoLiveCheck::class)->run())->firstWhere('label', 'Backup fuori dal server')['status']);

        config(['lamess.offsite_backup.password' => str_repeat('a', OffsiteBackup::MIN_PASSWORD - 1)]);
        $this->assertContains('LAMESS_BACKUP_PASSWORD (almeno 16 caratteri)', app(OffsiteBackup::class)->missing());
    }

    /** Firma calcolata anche con botocore (SDK ufficiale di AWS) sugli stessi dati. */
    public function test_la_firma_coincide_con_quella_ufficiale(): void
    {
        $this->assertSame('eu-south-1', ObjectStorageClient::region('s3.eu-south-1.amazonaws.com'));
        $auth = ObjectStorageClient::authorization('s3.eu-central-003.backblazeb2.com', '/lamess-backup/database/a.zip', hash('sha256', 'prova'), '20261228T021500Z', 'eu-central-003', 'CHIAVE', 'segreto');
        $this->assertStringEndsWith('Signature=d2edf37c93373030f7666f06c3e0cd365576f251db0fa8e44e86c47bd5b8bbaa', $auth);
    }

    public function test_la_pagina_backup_spiega_cosa_manca(): void
    {
        $this->actingAs(User::factory()->role('super_admin')->create())->get('/admin/backup')
            ->assertOk()->assertSee('Copia fuori dal server')->assertSee('LAMESS_BACKUP_ENDPOINT')->assertDontSee('Invia copia esterna ora');
        $this->configure();
        $this->get('/admin/backup')->assertOk()->assertSee('Invia copia esterna ora')->assertDontSee(self::PASSWORD);
    }
}
