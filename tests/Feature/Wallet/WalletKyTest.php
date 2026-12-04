<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Domain\Access\Roles;
use App\Domain\Payouts\PayoutService;
use App\Domain\Periods\PeriodService;
use App\Domain\Wallet\WalletException;
use App\Domain\Wallet\WalletService;
use App\Domain\Wallet\WithdrawalService;
use App\Models\Consultant;
use App\Models\Payout;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Notifications\WithdrawalRequestedAdmin;
use App\Notifications\WithdrawalStatusMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\NetworkDb;
use Tests\TestCase;

/** Tasca a due valute (€ e KY): saldi separati, prelievo in KY, «Segna come pagato» una sola volta, email agli admin. */
final class WalletKyTest extends TestCase
{
    use NetworkDb;
    use RefreshDatabase;

    private function payable(Consultant $c, bool $iban = true): Consultant
    {
        $c->update(['user_id' => User::factory()->create()->id, 'kyc_status' => 'verified'] + ($iban ? ['iban' => 'IT60X0542811101000000123456', 'iban_holder' => $c->name] : []));

        return $c->refresh();
    }

    /** A Diamond sopra B Crystal; B vende 8.000 PV ⇒ A ha 888 € di compensi in Tasca; poi 500 KY di premi contest. */
    private function incaricataWithEurAndKy(bool $iban = true): Consultant
    {
        $p = $this->openPeriod('2026-10', $this->plan(['payout_mode' => 'on_request']));
        $a = $this->payable($this->consultant('A', null, 'DIAMOND'), $iban);
        $b = $this->payable($this->consultant('B', $a, 'CRYSTAL'));
        $this->sale($p, $b, '8000');
        app(PeriodService::class)->calculate($p, 'official');
        app(PeriodService::class)->close($p);
        app(WalletService::class)->post($a, 'contest_award', '500', 'Premio contest Test', ['currency' => WalletTransaction::KY]);
        User::factory()->role(Roles::SUPER_ADMIN)->create();
        $this->actingAs(User::factory()->role(Roles::SUPER_ADMIN)->create());

        return $a->refresh();
    }

    public function test_eur_and_ky_balances_are_separate(): void
    {
        $a = $this->incaricataWithEurAndKy();
        $w = app(WalletService::class);

        $this->assertSame('888.00', (string) $w->balance($a->id));
        $this->assertSame('500.00', (string) $w->balance($a->id, WalletTransaction::KY));
        $this->assertSame('500.00', $w->situation($a, null, WalletTransaction::KY)['available']);
        $this->assertSame('500.00', (string) WalletTransaction::where('currency', 'ky')->firstOrFail()->balance_after); // saldo progressivo per valuta
    }

    public function test_ky_withdrawal_is_paid_once_and_scales_only_the_ky_balance(): void
    {
        $a = $this->incaricataWithEurAndKy();
        $svc = app(WithdrawalService::class);
        $w = app(WalletService::class);

        $r = $svc->request($a, '200', WalletTransaction::KY);
        $this->assertSame('ky', $r->currency);
        $this->assertSame('300.00', $w->situation($a, null, WalletTransaction::KY)['available']); // 200 impegnati
        $this->assertSame('500.00', (string) $w->balance($a->id, WalletTransaction::KY)); // non ancora scalati

        $r = $svc->approve($r);
        $this->assertSame(WithdrawalRequest::APPROVED, $r->status);
        $this->assertNull($r->payout_id); // nessun Pagamento SEPA per i KY

        $r = $svc->markPaid($r, 'KM-001');
        $this->assertSame(WithdrawalRequest::PAID, $r->status);
        $this->assertSame('300.00', (string) $w->balance($a->id, WalletTransaction::KY));
        $this->assertSame('300.00', $w->situation($a, null, WalletTransaction::KY)['available']);
        $this->assertSame('888.00', (string) $w->balance($a->id)); // i € non si toccano

        try {
            $svc->markPaid($r->refresh(), 'KM-001');
            $this->fail('Un prelievo già pagato non si paga due volte.');
        } catch (WalletException $e) {
            $this->assertStringContainsString('già stata pagata', $e->getMessage());
        }
        $this->assertSame(1, WalletTransaction::where('withdrawal_request_id', $r->id)->count());
        $this->assertSame('300.00', (string) $w->balance($a->id, WalletTransaction::KY));
    }

    public function test_a_ky_request_cannot_be_paid_before_approval_or_after_rejection(): void
    {
        $a = $this->incaricataWithEurAndKy();
        $svc = app(WithdrawalService::class);

        $r = $svc->request($a, '100', WalletTransaction::KY);
        try {
            $svc->markPaid($r, null);
            $this->fail('Si paga solo una richiesta approvata.');
        } catch (WalletException) {
            $this->assertTrue(true);
        }
        $svc->reject($r, 'Dati non corretti');
        $this->expectException(WalletException::class);
        $svc->markPaid($r->refresh(), null);
    }

    public function test_ky_limits_minimum_available_and_no_iban_needed(): void
    {
        $a = $this->incaricataWithEurAndKy(iban: false);
        $svc = app(WithdrawalService::class);

        // senza IBAN i € sono bloccati, i KY no
        $this->assertContains('IBAN mancante', app(WalletService::class)->situation($a)['reasons']);
        $this->assertSame([], app(WalletService::class)->situation($a, null, WalletTransaction::KY)['reasons']);

        try {
            $svc->request($a, '5', WalletTransaction::KY);
            $this->fail('Sotto il minimo.');
        } catch (WalletException $e) {
            $this->assertStringContainsString('minimo', $e->getMessage());
        }
        $svc->request($a, '400', WalletTransaction::KY);
        $this->expectException(WalletException::class); // restano 100: due richieste non superano mai il saldo
        $svc->request($a, '150', WalletTransaction::KY);
    }

    public function test_manual_ky_adjustment_is_for_the_super_admin_only(): void
    {
        $a = $this->incaricataWithEurAndKy(); // agisce come super admin
        $w = app(WalletService::class);

        $w->adjust($a, '50', 'Accredito di prova', WalletTransaction::KY);
        $this->assertSame('550.00', (string) $w->balance($a->id, WalletTransaction::KY));
        $this->assertSame('888.00', (string) $w->balance($a->id)); // i € non si toccano
        $this->assertSame('ky', WalletTransaction::where('type', 'manual_adjustment')->firstOrFail()->currency);

        $this->actingAs(User::factory()->role(Roles::ADMIN)->create());
        $this->expectException(WalletException::class);
        $w->adjust($a, '10', 'Non consentito', WalletTransaction::KY);
    }

    public function test_the_tasca_page_shows_both_balances_and_a_single_withdrawal_form(): void
    {
        $a = $this->incaricataWithEurAndKy();

        $res = $this->actingAs($a->user)->get('/area/wallet')->assertOk()
            ->assertSee('Compensi in euro')->assertSee('KMoney (KY)')->assertSee('500 KY')->assertSee('888,00')
            ->assertSee('Preleva in euro')->assertSee('Preleva in KY');
        $this->assertSame(1, substr_count($res->getContent(), 'action="/area/wallet/prelievo"'));

        // un prelievo in KY dal modulo unico
        $this->actingAs($a->user)->post('/area/wallet/prelievo', ['currency' => 'ky', 'amount' => '120'])->assertRedirect();
        $this->assertSame('ky', WithdrawalRequest::firstOrFail()->currency);
        $this->actingAs($a->user)->post('/area/wallet/prelievo', ['currency' => 'ky', 'amount' => '900'])->assertSessionHasErrors('amount');
    }

    public function test_ky_withdrawal_needs_verified_kyc(): void
    {
        $a = $this->incaricataWithEurAndKy();
        $a->update(['kyc_status' => 'pending']);
        $this->expectException(WalletException::class);
        app(WithdrawalService::class)->request($a->refresh(), '100', WalletTransaction::KY);
    }

    public function test_eur_payout_cannot_be_marked_paid_twice(): void
    {
        $a = $this->incaricataWithEurAndKy();
        $svc = app(WithdrawalService::class);
        $r = $svc->approve($svc->request($a, '100'));
        $payout = $r->payout;
        $payouts = app(PayoutService::class);

        $payouts->markPaid($payout, 'CRO1', new \DateTimeImmutable('2026-11-18'));
        $before = WalletTransaction::where('withdrawal_request_id', $r->id)->count();
        $this->assertSame('788.00', (string) app(WalletService::class)->balance($a->id));

        try {
            $payouts->markPaid($payout->refresh(), 'CRO1', new \DateTimeImmutable('2026-11-18'));
            $this->fail('Un pagamento già pagato non si paga due volte.');
        } catch (\Throwable) {
            $this->assertTrue(true);
        }
        $svc->onPaid($payout->refresh()); // anche richiamato direttamente non scrive di nuovo
        $this->assertSame($before, WalletTransaction::where('withdrawal_request_id', $r->id)->count());
        $this->assertSame('788.00', (string) app(WalletService::class)->balance($a->id));
        $this->assertSame(Payout::PAID, $payout->refresh()->status);
    }

    public function test_admins_and_the_incaricata_get_an_email_for_every_request(): void
    {
        config(['lamess.mail_enabled' => true]);
        $a = $this->incaricataWithEurAndKy();
        $admin = User::factory()->role(Roles::ADMIN)->create(['email' => 'admin@example.test']);
        Notification::fake();

        $ky = app(WithdrawalService::class)->request($a, '120', WalletTransaction::KY);
        $eur = app(WithdrawalService::class)->request($a, '100');

        Notification::assertSentOnDemand(WithdrawalRequestedAdmin::class, function (WithdrawalRequestedAdmin $n, array $channels, object $notifiable) use ($ky) {
            return $n->request->is($ky) && str_contains($n->summary(), 'ha richiesto di prelevare 120 KY')
                && in_array('admin@example.test', (array) $notifiable->routes['mail'], true);
        });
        Notification::assertSentOnDemand(WithdrawalRequestedAdmin::class, fn (WithdrawalRequestedAdmin $n) => $n->request->is($eur) && str_contains($n->summary(), 'ha richiesto di prelevare € 100,00'));
        Notification::assertSentTo($a->user, WithdrawalStatusMail::class, fn (WithdrawalStatusMail $n) => $n->event === WithdrawalStatusMail::RECEIVED);
        $this->assertNotNull($admin);
    }

    public function test_a_failing_mail_never_blocks_the_request(): void
    {
        config(['lamess.mail_enabled' => true]);
        $a = $this->incaricataWithEurAndKy();
        Notification::shouldReceive('route')->andThrow(new \RuntimeException('smtp giù'));

        $r = app(WithdrawalService::class)->request($a, '100', WalletTransaction::KY);
        $this->assertSame(WithdrawalRequest::REQUESTED, $r->refresh()->status);
    }
}
