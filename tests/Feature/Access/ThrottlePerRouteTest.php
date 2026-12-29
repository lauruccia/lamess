<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class ThrottlePerRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.open' => true]);
    }

    /** Bug del 29/12/2026: la home mandava 10 segnalazioni CSP e chi accedeva entro un minuto riceveva 429 con la password giusta. */
    public function test_le_segnalazioni_del_browser_non_consumano_i_tentativi_di_accesso(): void
    {
        $user = User::factory()->role('customer')->create(['email' => 'cliente@example.test', 'password' => 'Password-Giusta-123']);
        for ($i = 0; $i < 30; $i++) {
            $this->call('POST', '/csp-segnalazioni', [], [], [], [], '{}')->assertNoContent();
        }
        $this->call('POST', '/csp-segnalazioni', [], [], [], [], '{}')->assertStatus(429);

        $this->post('/accedi', ['email' => 'cliente@example.test', 'password' => 'Password-Giusta-123'])->assertRedirect('/area');
        $this->assertAuthenticatedAs($user);
    }

    public function test_gli_accessi_restano_dieci_al_minuto_per_ip_anche_cambiando_email(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/accedi', ['email' => "x{$i}@example.test", 'password' => 'sbagliata'])->assertRedirect();
        }
        $this->post('/accedi', ['email' => 'altra@example.test', 'password' => 'sbagliata'])->assertStatus(429);
    }

    public function test_cambiare_il_parametro_dell_indirizzo_non_azzera_il_conteggio(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->get("/i/pagina-{$i}");
        }
        $this->get('/i/un-altra')->assertStatus(429);
    }

    public function test_il_sito_pubblico_non_carica_font_da_google(): void
    {
        $this->get('/')->assertOk()->assertDontSee('fonts.googleapis.com')->assertSee('/css/lamess-tokens.css');
        foreach (File::allFiles(resource_path('views/site')) as $view) {
            $this->assertStringNotContainsString('fonts.googleapis.com', $view->getContents(), $view->getRelativePathname());
        }
    }
}
