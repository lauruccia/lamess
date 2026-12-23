<?php

declare(strict_types=1);

namespace Tests\Feature\Payouts;

use App\Domain\Engine\Calc\KosmosCalculator;
use App\Domain\Engine\Calc\PeriodCalculator;
use App\Domain\Engine\Plan\PlanLoader;
use App\Domain\Network\ConsultantConversion;
use App\Domain\Orders\OrderService;
use App\Domain\Periods\SnapshotBuilder;
use App\Models\CompPlanVersion;
use App\Models\Consultant;
use App\Models\Period;
use App\Models\Product;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NetworkDb;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** L'ordine fatto da cliente vale anche per chi lo ha fatto, quando diventa incaricato, per i mesi che restano (Laura, 23/12/2026). */
final class PromotedClientTest extends TestCase
{
    use NetworkDb;
    use RefreshDatabase;
    use ShopDb;

    private CompPlanVersion $version;

    private Consultant $sponsor;

    /** @var array<string, Period> */
    private array $periods = [];

    /** @param array<string, string> $policies */
    private function start(string $at = '2026-12-10 10:00', array $policies = []): void
    {
        $this->travelTo($this->at($at));
        $data = json_decode((string) file_get_contents(base_path('config/lamess/'.PlanLoader::INCARICATI_FILE)), true);
        $data['policies'] = $policies + ['activity_month_rule' => 'current_or_previous', 'kosmos_rank_maintenance' => 'none', 'kosmos_client_count' => 'period_buyers'];
        $data['kosmos']['client_rule'] = 'any_order';
        $this->version = CompPlanVersion::createFromArray('Incaricati', $data, CompPlanVersion::ACTIVE);
        $this->shipping();
        $this->period(substr($at, 0, 7));
        $this->sponsor = $this->consultant('S', null, 'CRYSTAL', '2026-10-01 08:00');
        $this->sponsor->update(['user_id' => User::factory()->create(['name' => 'Incaricato S'])->id]);
    }

    private function period(string $code): Period
    {
        return $this->periods[$code] ??= $this->openPeriod($code, $this->version);
    }

    private function box(int $months, int $clients = 1): Product
    {
        return Product::where('sku', "BOX{$months}-{$clients}")->first() ?? $this->product("BOX{$months}-{$clients}", '200.00', ['customer_validity_months' => $months, 'customer_count' => $clients]);
    }

    private function buys(User $user, Product $p): void
    {
        $this->period(now('Europe/Rome')->format('Y-m'));
        $svc = app(OrderService::class);
        $svc->markPaid($svc->place($user->fresh(), [$p->id => 1], 'IT', 'transfer', $this->billing()));
    }

    private function promote(User $user): Consultant
    {
        $c = app(ConsultantConversion::class)->promoteToConsultant($user->fresh(), null, 'prova');
        $c->update(['since' => now()]); // la promozione usa l'ora vera, non quella simulata dal test

        return $c;
    }

    private function clients(Consultant $c, string $month): int
    {
        $in = SnapshotBuilder::build($this->period($month));

        return KosmosCalculator::clientCounts($in->plan, $in->period, $in->movements, [], $in->customerFirstPurchase, $in->customerCoverage)[(string) $c->id] ?? 0;
    }

    public function test_the_order_counts_for_both_until_its_original_expiry(): void
    {
        $this->start();
        $user = $this->buyer($this->sponsor);
        $this->buys($user, $this->box(12));
        $this->travelTo($this->at('2027-02-10 10:00'));
        $new = $this->promote($user);

        foreach (['2026-12' => [1, 0], '2027-01' => [1, 0], '2027-02' => [1, 1], '2027-12' => [1, 1], '2028-01' => [0, 0]] as $month => $expected) {
            $this->assertSame($expected, [$this->clients($this->sponsor, $month), $this->clients($new, $month)], $month);
        }
    }

    public function test_promotion_in_the_month_of_the_order_counts_at_once_and_an_expired_order_never(): void
    {
        $this->start();
        $same = $this->buyer($this->sponsor);
        $this->buys($same, $this->box(1));
        $late = $this->buyer($this->sponsor);
        $late->profile()->update(['tax_code' => 'VRDLGU80A01H501X']);
        $this->buys($late, $this->box(1));
        $a = $this->promote($same);
        $this->assertSame(1, $this->clients($a, '2026-12'));
        $this->assertSame(1, $this->clients($a, '2027-01'));
        $this->assertSame(0, $this->clients($a, '2027-02'));

        $this->travelTo($this->at('2027-02-10 10:00'));
        $b = $this->promote($late);
        $this->assertSame(0, $this->clients($b, '2027-02'));
    }

    public function test_a_later_own_purchase_is_added_after_the_expiry_and_stays_one_client(): void
    {
        $this->start();
        $user = $this->buyer($this->sponsor);
        $this->buys($user, $this->box(3)); // gennaio - marzo
        $new = $this->promote($user);
        $this->travelTo($this->at('2027-01-10 10:00'));
        $this->buys($user, $this->box(2)); // si somma: aprile - maggio

        $this->assertSame([1, 1, 1, 0], array_map(fn ($m) => $this->clients($new, $m), ['2027-01', '2027-03', '2027-05', '2027-06']));
        $this->assertSame([1, 0], array_map(fn ($m) => $this->clients($this->sponsor, $m), ['2027-03', '2027-04']), 'l\'acquisto da incaricato non allunga il punto dello sponsor');
    }

    public function test_months_before_the_rule_do_not_change(): void
    {
        $this->start('2026-11-05 10:00');
        $user = $this->buyer($this->sponsor);
        $this->buys($user, $this->box(12));
        $new = $this->promote($user);

        $this->assertSame([0, 1], [$this->clients($new, '2026-11'), $this->clients($new, '2026-12')]);
        $this->assertSame(1, $this->clients($this->sponsor, '2026-11'));
    }

    public function test_nothing_is_carried_when_own_purchases_do_not_count(): void
    {
        $this->start(policies: ['kosmos_own_purchase_as_client' => 'off']);
        $user = $this->buyer($this->sponsor);
        $this->buys($user, $this->box(12));
        $new = $this->promote($user);

        $this->assertSame([1, 0], [$this->clients($this->sponsor, '2026-12'), $this->clients($new, '2026-12')]);
        $this->assertArrayNotHasKey((string) $new->id, SnapshotBuilder::build($this->period('2026-12'))->customerFirstPurchase);
    }

    public function test_the_carried_order_is_one_of_the_clients_of_the_structure_bonus_and_pays_no_new_commission(): void
    {
        $this->start();
        $user = $this->buyer($this->sponsor);
        $this->buys($user, $this->box(12));
        $new = $this->promote($user);
        $lines = fn (string $bonus) => array_values(array_filter(PeriodCalculator::calculate(SnapshotBuilder::build($this->period('2026-12')))->lines, fn ($l) => $l->bonus === $bonus));
        $this->assertCount(1, $lines('direct'), 'un solo ordine, un solo compenso diretto');
        $this->assertSame((string) $this->sponsor->id, $lines('direct')[0]->beneficiaryId);

        $this->travelTo($this->at('2026-12-15 10:00'));
        $this->buys($this->buyer($new), $this->box(1));
        $this->assertCount(0, $lines('structure'), 'con 2 clienti il bonus non scatta');
        $this->buys($this->buyer($new), $this->box(1));
        $this->assertCount(1, $lines('structure'), 'ordine da cliente + 2 clienti nuovi = 3');
        $this->assertSame((string) $new->id, $lines('structure')[0]->sourcePartnerId);
    }

    public function test_my_customers_shows_the_point_to_both(): void
    {
        $this->start();
        $user = $this->buyer($this->sponsor);
        $user->profile()->update(['first_name' => 'Ex', 'last_name' => 'Cliente']);
        $this->buys($user, $this->box(3));
        $this->travelTo($this->at('2027-01-10 10:00'));
        $this->period('2027-01');
        $this->promote($user);

        $this->actingAs($this->sponsor->user)->get('/area/clienti')->assertOk()->assertSee('Ex Cliente')->assertSee('ora incaricato')
            ->assertSee('vale fino al 31/03/2027')->assertDontSee($user->email);
        $this->get('/area/clienti?q=Cliente')->assertOk()->assertSee('Ex Cliente')->assertDontSee('Nessun cliente per ora');
        $this->get('/area/clienti?mese=2027-04')->assertOk()->assertDontSee('Ex Cliente');
        $this->get('/area/clienti?stato=senza-ordini')->assertOk()->assertDontSee('Ex Cliente');

        $this->actingAs($user->fresh())->get('/area/clienti')->assertOk()->assertSee('vale fino al 31/03/2027')->assertSee('Conta ancora');
        $this->get('/area/clienti?mese=2026-12')->assertOk()->assertSee('Non ancora cliente');
    }

    public function test_intervals_keep_own_purchases_before_the_start_month(): void
    {
        $o = fn (string $at, int $months, int $clients = 1) => ['at' => new DateTimeImmutable($at), 'months' => $months, 'clients' => $clients];
        $dec = KosmosCalculator::monthIndex(new DateTimeImmutable('2026-12-01'));

        $this->assertSame(
            [[$dec - 1, $dec - 1, 2], [$dec, $dec + 1, 1], [$dec + 2, $dec + 3, 2]],
            KosmosCalculator::carriedIntervals([$o('2026-10-05', 3)], [$o('2026-10-20', 2, 2)], $dec),
        );
    }
}
