<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\Access\Impersonation;
use App\Models\AuditEntry;
use App\Models\KycDocument;
use App\Models\Payout;
use App\Models\User;
use App\Support\HostGuard;
use App\Support\PasswordRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OnboardingDb;
use Tests\TestCase;

/** Piccoli rafforzamenti dell'analisi di sicurezza del 02/12/2026: «Accedi come», export in POST, traccia degli accessi, host e password. */
final class HardeningTest extends TestCase
{
    use OnboardingDb;
    use RefreshDatabase;

    // ---- «Accedi come»: le azioni che muovono soldi o identità restano bloccate ----

    /** @return array<string, array{0: string, 1: string}> */
    public static function blockedRoutes(): array
    {
        return [
            'cessione' => ['POST', 'area/cessione'],
            'annulla cessione' => ['POST', 'area/cessione/{transfer}/annulla'],
            'profilo e dati fiscali' => ['POST', 'area/profilo'],
            'richiesta pagina' => ['POST', 'area/pagina/richiesta'],
            'riprova pagamento ordine' => ['POST', 'area/ordini/{order}/riprova'],
            'resto ordine' => ['POST', 'area/ordini/{order}/resto'],
            'annulla ordine' => ['POST', 'area/ordini/{order}/annulla'],
            'reso ordine' => ['POST', 'area/ordini/{order}/reso'],
            'azioni abbonamento' => ['POST', 'area/abbonamenti/{subscription}/{action}'],
            'carta abbonamento' => ['POST', 'area/abbonamenti/{subscription}/carta'],
            'indirizzo abbonamento' => ['POST', 'area/abbonamenti/{subscription}/indirizzo'],
        ];
    }

    #[DataProvider('blockedRoutes')]
    public function test_le_rotte_sensibili_hanno_il_blocco_accedi_come(string $method, string $uri): void
    {
        $route = Route::getRoutes()->match(Request::create('/'.str_replace(['{transfer}', '{order}', '{subscription}', '{action}'], ['1', '1', '1', 'pausa'], $uri), $method));

        $this->assertContains('impersonation.safe', $route->gatherMiddleware(), "Manca impersonation.safe su {$method} /{$uri}");
    }

    public function test_con_accedi_come_attivo_la_cessione_e_il_profilo_sono_bloccati(): void
    {
        $admin = User::factory()->role('super_admin')->create();
        $target = User::factory()->create();

        foreach (['/area/cessione', '/area/profilo'] as $url) {
            $this->actingAs($target)->withSession([Impersonation::SESSION_KEY => $admin->id])
                ->from('/area')->post($url, [])->assertRedirect('/area')->assertSessionHas('impersonation_blocked');
        }
    }

    // ---- L'export dei bonifici cambia stato: solo POST ----

    public function test_l_export_dei_bonifici_non_parte_piu_con_una_semplice_visita(): void
    {
        $this->actingAs(User::factory()->role('super_admin')->create());

        $this->get('/admin-files/export/payouts')->assertStatus(405);
        $this->assertSame(0, Payout::whereNotNull('exported_at')->count());
    }

    public function test_l_export_dei_bonifici_in_post_e_riservato_a_chi_ha_il_permesso(): void
    {
        $this->actingAs(User::factory()->create())->post('/admin-files/export/payouts')->assertForbidden();
        $this->actingAs(User::factory()->role('super_admin')->create())->post('/admin-files/export/payouts')->assertOk();
        $this->assertTrue(AuditEntry::where('action', 'export.payouts')->exists());
    }

    // ---- Chi apre un file riservato lascia traccia ----

    public function test_l_apertura_di_un_documento_d_identita_finisce_nell_audit(): void
    {
        Storage::fake();
        Storage::put('kyc/x.pdf', 'contenuto');
        $c = $this->activeSponsor();
        $doc = KycDocument::create(['consultant_id' => $c->id, 'type' => 'id_document', 'path' => 'kyc/x.pdf', 'original_name' => 'x.pdf', 'status' => 'approved']);

        $this->actingAs(User::factory()->create())->get("/admin-files/kyc/{$doc->id}")->assertForbidden();
        $this->assertFalse(AuditEntry::where('action', 'file.accessed')->exists());

        $this->actingAs(User::factory()->role()->create())->get("/admin-files/kyc/{$doc->id}")->assertOk();
        $e = AuditEntry::where('action', 'file.accessed')->firstOrFail();
        $this->assertStringContainsString("n. {$doc->id}", $e->description);
        $this->assertStringContainsString($c->code, $e->description);
        $this->assertStringNotContainsString('x.pdf', $e->description.json_encode($e->changes));
    }

    public function test_l_apertura_di_un_contratto_finisce_nell_audit(): void
    {
        $this->plan();
        $contract = $this->signedContract($this->fan($this->activeSponsor()));

        $this->actingAs(User::factory()->role()->create())->get("/admin-files/contract/{$contract->id}")->assertOk();

        $this->assertTrue(AuditEntry::where('action', 'file.accessed')->where('description', 'like', "%contratto firmato n. {$contract->id}%")->exists());
    }

    // ---- Host falsificato ----

    public function test_con_un_host_falsificato_i_link_usano_il_dominio_del_sito(): void
    {
        URL::forceRootUrl(null);
        $forced = HostGuard::apply(Request::create('https://evil.example/password-dimenticata'), 'https://www.lamess.it');

        $this->assertTrue($forced);
        $this->assertSame('https://www.lamess.it/password-reset/abc', URL::to('/password-reset/abc'));
    }

    public function test_con_l_host_giusto_o_la_sua_variante_non_cambia_nulla(): void
    {
        foreach (['https://www.lamess.it/x', 'https://lamess.it/x', 'https://LAMESS.it/x'] as $url) {
            URL::forceRootUrl(null);
            $this->assertFalse(HostGuard::apply(Request::create($url), 'https://www.lamess.it'), $url);
        }
        URL::forceRootUrl(null);
        $this->assertFalse(HostGuard::apply(Request::create('https://altro.lamess.it/x'), 'https://www.lamess.it', ['altro.lamess.it']));
    }

    public function test_il_dominio_con_accento_vale_anche_in_formato_punycode(): void
    {
        if (! function_exists('idn_to_ascii')) {
            $this->markTestSkipped('Estensione intl assente.');
        }
        URL::forceRootUrl(null);

        $this->assertFalse(HostGuard::apply(Request::create('https://www.xn--lamss-6ra.it/'), 'https://www.lamèss.it'));
        $this->assertFalse(HostGuard::apply(Request::create('https://xn--lamss-6ra.it/'), 'https://www.xn--lamss-6ra.it'));
        $this->assertTrue(HostGuard::apply(Request::create('https://evil.example/'), 'https://www.lamèss.it'));
    }

    // ---- Password già comparse in violazioni di dati ----

    public function test_una_password_compromessa_viene_rifiutata_e_una_nuova_accettata(): void
    {
        config(['lamess.password_leak_check' => true]);
        $leaked = 'Password123456';
        $hash = strtoupper(sha1($leaked));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($hash, 5).":42\nABCDEF0123456789ABCDEF0123456789ABC:1", 200)]);

        $this->assertTrue(Validator::make(['password' => $leaked], ['password' => [PasswordRules::min(10)]])->fails());

        Http::fake(['api.pwnedpasswords.com/*' => Http::response('ABCDEF0123456789ABCDEF0123456789ABC:1', 200)]);
        $this->assertFalse(Validator::make(['password' => 'una-frase-lunga-mai-vista-9731'], ['password' => [PasswordRules::min(10)]])->fails());
    }

    public function test_se_il_servizio_non_risponde_la_password_passa(): void
    {
        config(['lamess.password_leak_check' => true]);
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 503)]);

        $this->assertFalse(Validator::make(['password' => 'una-frase-lunga-mai-vista-9731'], ['password' => [PasswordRules::min(10)]])->fails());
    }

    public function test_la_lunghezza_minima_resta_obbligatoria_anche_senza_controllo_esterno(): void
    {
        config(['lamess.password_leak_check' => false]);

        $this->assertTrue(Validator::make(['password' => 'corta1'], ['password' => [PasswordRules::min(10)]])->fails());
    }

    // ---- CSP: poche regole attive, il resto solo in segnalazione, mai sul back-office ----

    public function test_la_csp_c_e_sul_sito_ma_non_sul_back_office(): void
    {
        $this->get('/accedi')->assertHeader('Content-Security-Policy', "base-uri 'self'; object-src 'none'; frame-ancestors 'self'")
            ->assertHeader('Content-Security-Policy-Report-Only');
        $this->get('/admin/login')->assertHeaderMissing('Content-Security-Policy')->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_le_segnalazioni_csp_finiscono_nel_log_una_volta_sola(): void
    {
        Log::spy();
        $report = json_encode(['csp-report' => ['effective-directive' => 'script-src-elem', 'blocked-uri' => "https://evil.example/x.js\n", 'document-uri' => 'https://sito.test/negozio?token=abc']]);
        foreach ([1, 2] as $i) {
            $this->call('POST', '/csp-segnalazioni', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $report)->assertNoContent();
        }
        $this->call('POST', '/csp-segnalazioni', [], [], [], [], 'non-json')->assertNoContent();

        Log::shouldHaveReceived('warning')->once()->with(\Mockery::type('string'), ['regola' => 'script-src-elem', 'origine' => 'evil.example', 'pagina' => '/negozio']);
    }

    // ---- Molti modelli hanno $guarded = []: l'input grezzo della richiesta non deve mai arrivarci ----

    public function test_nessun_controller_scrive_nei_modelli_l_input_grezzo(): void
    {
        $bad = [];
        foreach (File::allFiles(app_path('Http')) as $f) {
            if (preg_match('/(create|update|fill|forceFill|insert|updateOrCreate|firstOrCreate)\(\s*(\$\w+|request\(\))->(all|input|post|except)\(\s*\)?/i', $f->getContents()) === 1) {
                $bad[] = $f->getRelativePathname();
            }
        }
        $this->assertSame([], $bad, 'Usa solo campi validati o elencati uno per uno.');
    }
}
