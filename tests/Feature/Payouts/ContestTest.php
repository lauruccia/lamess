<?php

declare(strict_types=1);

namespace Tests\Feature\Payouts;

use App\Domain\Access\Roles;
use App\Domain\Contests\ContestService;
use App\Domain\Orders\OrderService;
use App\Domain\Wallet\WalletService;
use App\Filament\Resources\Contests\Pages\CreateContest;
use App\Filament\Resources\Contests\Pages\ListContests;
use App\Models\Consultant;
use App\Models\Contest;
use App\Models\ContestAward;
use App\Models\Order;
use App\Models\RankAchievement;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\NetworkDb;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** Contest e bonus temporanei: calcolo per obiettivo, soglie, conferma con accredito in Tasca, spegnimento. */
final class ContestTest extends TestCase
{
    use NetworkDb;
    use RefreshDatabase;
    use ShopDb;

    private Consultant $c;

    private Consultant $d;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan(['payout_mode' => 'on_request']);
        $this->shipping();
        $this->c = $this->consultant('C');
        $this->d = $this->consultant('D', $this->c);
    }

    private function sale(Consultant $to, string $net = '100.00'): Order
    {
        $svc = app(OrderService::class);

        return $svc->markPaid($svc->place($this->buyer($to), [$this->product('S'.uniqid(), $net)->id => 1], 'IT', 'transfer', $this->billing()));
    }

    /** @param list<array<string,mixed>> $tiers */
    private function contest(string $goal, array $tiers, array $over = []): Contest
    {
        return Contest::create($over + [
            'name' => 'Test', 'goal_type' => $goal, 'tiers' => $tiers, 'tier_mode' => 'highest', 'scope' => 'direct',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10), 'active' => true,
        ]);
    }

    public function test_new_customers_pays_only_the_highest_tier_and_never_twice(): void
    {
        foreach (range(1, 3) as $_) {
            $this->sale($this->c);
        }
        $contest = $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 2, 'amount' => 10], ['threshold' => 3, 'amount' => 25], ['threshold' => 5, 'amount' => 80]]);
        $svc = app(ContestService::class);

        $this->assertSame(1, $svc->calculate($contest)['new']);
        $a = ContestAward::firstOrFail();
        $this->assertSame($this->c->id, $a->consultant_id);
        $this->assertSame('25.00', (string) $a->amount);
        $this->assertSame('3', rtrim(rtrim((string) $a->reached_value, '0'), '.'));

        $this->assertSame(0, $svc->calculate($contest)['new'], 'un secondo calcolo non duplica');
        $this->assertSame(1, ContestAward::count());
    }

    public function test_cumulative_mode_pays_every_tier_reached(): void
    {
        $this->sale($this->c);
        $this->sale($this->c);
        $contest = $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 1, 'amount' => 5], ['threshold' => 2, 'amount' => 10], ['threshold' => 3, 'amount' => 30]], ['tier_mode' => 'cumulative']);

        $this->assertSame(2, app(ContestService::class)->calculate($contest)['new']);
        $this->assertSame('15.00', number_format((float) ContestAward::sum('amount'), 2, '.', ''));
    }

    public function test_a_customer_with_an_older_first_order_is_not_new_and_min_order_is_respected(): void
    {
        $old = $this->sale($this->c);
        $old->forceFill(['paid_at' => now()->subMonths(2)])->save();
        $old2 = $this->sale($this->c, '200.00'); // nuovo, ma sotto il minimo di 300
        $contest = $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 1, 'amount' => 10]], ['min_order' => 300]);

        $this->assertSame(0, app(ContestService::class)->calculate($contest)['new']);

        $contest->update(['min_order' => null]);
        $svc = app(ContestService::class);
        $this->assertSame(1, $svc->calculate($contest)['new']);
        $this->assertSame('1', rtrim(rtrim((string) ContestAward::firstOrFail()->reached_value, '0'), '.'), 'conta solo il cliente senza ordini precedenti');
        $this->assertNotNull($old2);
    }

    public function test_revenue_direct_or_whole_team(): void
    {
        $this->sale($this->c, '100.00');
        $this->sale($this->d, '300.00');
        $direct = $this->contest(Contest::REVENUE, [['threshold' => 350, 'amount' => 50]]);
        $team = $this->contest(Contest::REVENUE, [['threshold' => 350, 'amount' => 70]], ['scope' => 'team']);
        $svc = app(ContestService::class);

        $svc->calculate($direct);
        $this->assertSame(0, ContestAward::where('contest_id', $direct->id)->count(), 'in proprio C ha fatto solo 100');
        $svc->calculate($team);
        $a = ContestAward::where('contest_id', $team->id)->firstOrFail();
        $this->assertSame($this->c->id, $a->consultant_id, 'con la rete conta anche D');
    }

    public function test_new_team_counts_sponsored_consultants_in_the_period(): void
    {
        $this->consultant('E', $this->c);
        Consultant::where('code', 'D')->update(['since' => now()->subYear(), 'network_since' => now()->subYear()]);
        Consultant::where('code', 'E')->update(['since' => now(), 'network_since' => now()]);
        $contest = $this->contest(Contest::NEW_TEAM, [['threshold' => 1, 'amount' => 40]]);

        app(ContestService::class)->calculate($contest);
        $this->assertSame(1, ContestAward::count());
        $this->assertSame('1', rtrim(rtrim((string) ContestAward::firstOrFail()->reached_value, '0'), '.'), 'D era già nella rete prima del contest');
    }

    public function test_rank_goal_pays_who_reaches_the_rank_in_the_period(): void
    {
        RankAchievement::create(['consultant_id' => $this->c->id, 'rank_code' => 'CRYSTAL', 'achieved_at' => now(), 'effective_from' => now()->toDateString(), 'source' => 'manual']);
        RankAchievement::create(['consultant_id' => $this->d->id, 'rank_code' => 'CRYSTAL', 'achieved_at' => now()->subYear(), 'effective_from' => now()->subYear()->toDateString(), 'source' => 'manual']);
        $contest = $this->contest(Contest::RANK, [['rank' => 'CRYSTAL', 'amount' => 100]]);

        app(ContestService::class)->calculate($contest);
        $this->assertSame([$this->c->id], ContestAward::pluck('consultant_id')->all());
    }

    public function test_an_inactive_contest_calculates_nothing_and_confirm_credits_the_tasca_once(): void
    {
        $this->sale($this->c);
        $contest = $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 1, 'amount' => 20]], ['active' => false]);
        $svc = app(ContestService::class);

        $this->assertSame(0, $svc->calculateActive()['contests']);
        $this->assertSame(0, ContestAward::count());

        $contest->update(['active' => true]);
        $svc->calculateActive();
        $award = ContestAward::firstOrFail();
        $this->assertSame(ContestAward::CALCULATED, $award->status);

        $admin = User::factory()->role(Roles::SUPER_ADMIN)->create();
        $paid = $svc->confirm($award, $admin);
        $this->assertSame(ContestAward::PAID, $paid->status);
        $this->assertNotNull($paid->wallet_credited_at);
        $this->assertSame('20.00', (string) app(WalletService::class)->balance($this->c->id));

        $svc->creditToTasca($paid->refresh());
        $this->assertSame(1, WalletTransaction::where('consultant_id', $this->c->id)->where('type', 'contest_award')->count());

        $this->expectException(RuntimeException::class);
        $svc->cancel($paid->refresh());
    }

    public function test_a_calculated_award_can_be_cancelled_and_is_not_recreated(): void
    {
        $this->sale($this->c);
        $contest = $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 1, 'amount' => 20]]);
        $svc = app(ContestService::class);
        $svc->calculate($contest);
        $svc->cancel(ContestAward::firstOrFail(), 'errore');

        $svc->calculate($contest);
        $this->assertSame(1, ContestAward::count());
        $this->assertSame(ContestAward::CANCELLED, ContestAward::firstOrFail()->status);
    }

    public function test_duplicate_makes_an_inactive_copy_after_the_original(): void
    {
        $contest = $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 1, 'amount' => 20]]);
        $copy = app(ContestService::class)->duplicate($contest);

        $this->assertFalse($copy->active);
        $this->assertTrue($copy->starts_at > $contest->ends_at);
        $this->assertEquals($contest->starts_at->diffInSeconds($contest->ends_at), $copy->starts_at->diffInSeconds($copy->ends_at));
    }

    public function test_admin_list_page_renders(): void
    {
        $this->actingAs(User::factory()->role(Roles::SUPER_ADMIN)->create());
        $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 1, 'amount' => 20]]);

        Livewire::test(ListContests::class)->assertSuccessful()->assertSee('Test');
    }

    public function test_admin_creates_a_contest_from_the_form(): void
    {
        $this->actingAs(User::factory()->role(Roles::SUPER_ADMIN)->create());

        Livewire::test(CreateContest::class)->assertSuccessful()->fillForm([
            'name' => 'Fast Start', 'goal_type' => Contest::NEW_CUSTOMERS, 'tier_mode' => 'highest', 'active' => true,
            'starts_at' => now()->toDateTimeString(), 'ends_at' => now()->addDays(20)->toDateTimeString(),
            'tiers' => [['threshold' => 3, 'amount' => 30], ['threshold' => 6, 'amount' => 90]],
        ])->call('create')->assertHasNoFormErrors();

        $c = Contest::firstOrFail();
        $this->assertSame('Fast Start', $c->name);
        $this->assertCount(2, $c->tierList());
    }

    public function test_consultant_sees_progress_and_what_is_missing(): void
    {
        $this->sale($this->c);
        $this->sale($this->c);
        $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 3, 'amount' => 30], ['threshold' => 6, 'amount' => 90]], ['name' => 'Corsa clienti']);
        $this->c->forceFill(['user_id' => ($u = User::factory()->create())->id])->save();

        $this->actingAs($u)->get('/area/contest')->assertOk()->assertSee('Corsa clienti')->assertSee('2')->assertSee('Manca solo')->assertSee('30,00');
    }

    public function test_a_customer_without_consultant_role_cannot_open_the_contest_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/area/contest')->assertNotFound();
    }

    public function test_the_overview_shows_a_banner_for_the_running_contest(): void
    {
        $this->sale($this->c);
        $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 3, 'amount' => 30]], ['name' => 'Sfida di dicembre']);
        $this->c->forceFill(['user_id' => ($u = User::factory()->create())->id])->save();

        $this->actingAs($u)->get('/area')->assertOk()->assertSee('Contest in corso')->assertSee('Sfida di dicembre');
    }

    public function test_prizes_can_be_shown_in_kmoney_instead_of_euro(): void
    {
        $this->sale($this->c);
        $this->contest(Contest::NEW_CUSTOMERS, [['threshold' => 3, 'amount' => 30], ['threshold' => 5, 'amount' => 1250]], ['display_unit' => 'ky']);
        $this->c->forceFill(['user_id' => ($u = User::factory()->create())->id])->save();

        $this->actingAs($u)->get('/area/contest')->assertOk()->assertSee('1.250 KY', false)->assertSee('30 KY', false)->assertDontSee('€ 30,00', false);
        $this->assertSame('€ 30,00', Contest::make(['display_unit' => 'eur'])->money(30));
        $this->assertSame('30 KY', Contest::make(['display_unit' => 'ky'])->money(30));
    }
}
