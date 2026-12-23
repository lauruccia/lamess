<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Domain\Periods\PeriodService;
use App\Models\CommissionReceipt;
use App\Models\Consultant;
use App\Models\Payout;
use App\Models\Period;
use App\Models\Settlement;
use App\Models\StructureBonus;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Support\PortalStart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NetworkDb;
use Tests\TestCase;

/** L'incaricato non vede i compensi del sistema usato prima del portale (16/10/2026); ottobre 2026 resta visibile. */
final class PreviousSystemHiddenTest extends TestCase
{
    use NetworkDb;
    use RefreshDatabase;

    private Consultant $me;

    protected function setUp(): void
    {
        parent::setUp();
        $plan = $this->plan(['payout_mode' => 'on_request']);
        $this->me = $this->consultant('A');
        $this->me->update(['user_id' => User::factory()->create()->id, 'kyc_status' => 'verified', 'iban' => 'IT60X0542811101000000123456']);
        foreach (['2026-09' => '111.11', '2026-10' => '222.22'] as $code => $amount) {
            $period = $this->openPeriod($code, $plan);
            app(PeriodService::class)->calculate($period, 'official');
            $period->refresh()->update(['status' => Period::CLOSED, 'closed_at' => now()]);
            Settlement::create(['period_id' => $period->id, 'consultant_id' => $this->me->id, 'accrued' => $amount, 'held' => '0.00', 'lines_count' => 1, 'status' => 'paid']);
        }
        $this->actingAs($this->me->user);
    }

    private function receipt(string $number, string $issuedAt): CommissionReceipt
    {
        $payout = Payout::create(['consultant_id' => $this->me->id, 'period_id' => Period::where('code', '2026-10')->value('id'), 'amount' => '50.00', 'status' => Payout::PAID]);

        return CommissionReceipt::create([
            'number' => $number, 'consultant_id' => $this->me->id, 'payout_id' => $payout->id, 'regime' => 'occasional', 'issued_at' => $issuedAt,
            'gross' => '50.00', 'net' => '50.00', 'dispute_deadline_at' => $issuedAt, 'status' => 'accepted',
        ]);
    }

    public function test_the_start_is_midnight_in_italy_and_gives_the_first_month_and_week(): void
    {
        $this->assertSame('2026-10-15 22:00:00', PortalStart::at()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10', PortalStart::month());
        $this->assertSame('2026-W42', PortalStart::week());
    }

    public function test_statements_before_october_are_hidden_from_the_consultant(): void
    {
        $this->get('/area/statini')->assertOk()->assertSee('222,22')->assertDontSee('111,11')->assertDontSee('2026-09');
        $this->get('/area/statini/2026-09')->assertNotFound();
        $this->get('/area/statini/2026-09/pdf')->assertNotFound();
        $this->get('/area')->assertOk()->assertDontSee('111,11');
    }

    public function test_old_withdrawals_and_receipts_are_hidden_also_from_direct_links(): void
    {
        $old = WithdrawalRequest::create([
            'consultant_id' => $this->me->id, 'gross' => '167.00', 'net' => '134.54', 'iban' => 'IT60X0542811101000000123456', 'status' => WithdrawalRequest::REQUESTED,
            'requested_at' => '2026-07-17 16:56:41', 'due_by' => '2026-07-24', 'source' => 'odoo', 'document_path' => 'x.pdf',
        ]);
        $hidden = $this->receipt('COMM/OLD', '2026-10-15 21:59:59');
        $this->get('/area/wallet')->assertOk()->assertDontSee('167,00');
        $visible = $this->receipt('RP/NEW', '2026-10-15 22:00:00');

        $this->get("/area/wallet/prelievo/{$old->id}/documento")->assertNotFound();
        $this->post("/area/wallet/prelievo/{$old->id}/annulla")->assertNotFound();
        $this->get('/area/ricevute')->assertOk()->assertSee('RP/NEW')->assertDontSee('COMM/OLD');
        $this->get("/area/ricevute/{$hidden->id}")->assertNotFound();
        $this->get("/area/ricevute/{$hidden->id}/pdf")->assertNotFound();
        $this->get("/area/ricevute/{$visible->id}")->assertOk();
    }

    public function test_old_bonus_weeks_and_earning_months_are_hidden(): void
    {
        foreach (['2026-10-08 10:00:00' => '33.33', '2026-10-17 10:00:00' => '44.44'] as $confirmedAt => $amount) {
            StructureBonus::create([
                'bonus_key' => $confirmedAt, 'beneficiary_id' => $this->me->id, 'amount' => $amount, 'engine_status' => 'accrued',
                'status' => StructureBonus::CONFIRMED, 'confirmed_at' => $confirmedAt,
            ]);
        }
        $this->get('/area/statini-bonus')->assertOk()->assertSee('44,44')->assertDontSee('33,33');
        $this->get('/area/statini-bonus/2026-W41')->assertNotFound();
        $this->get('/area/statini-bonus/2026-W42')->assertOk();
        $this->get('/area/compensi?mese=2026-09')->assertOk()->assertSee('2026-10')->assertDontSee('2026-09');
    }
}
