<?php

declare(strict_types=1);

namespace App\Domain\Periods;

use App\Domain\Engine\Calc\KosmosCalculator;
use App\Domain\Engine\Model\AchievedRank;
use App\Domain\Engine\Model\HeldRankAward;
use App\Domain\Engine\Model\InstallmentDue;
use App\Domain\Engine\Model\Movement;
use App\Domain\Engine\Model\Node;
use App\Domain\Engine\Model\OriginalLine;
use App\Domain\Engine\Model\PeriodInput;
use App\Domain\Engine\Model\PriorState;
use App\Domain\Engine\Plan\PlanConfig;
use App\Domain\Engine\Support\Num;
use App\Domain\Engine\Support\PeriodKey;
use App\Models\Consultant;
use App\Models\ConsultantPeriodStat;
use App\Models\Period;
use App\Models\PvMovement;
use App\Models\RankAchievement;
use App\Models\RankAward;
use App\Models\RankBonusInstallment;
use App\Models\RankHelp;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/** Costruisce lo snapshot (PeriodInput) dal database. Unico ponte DB → motore. */
final class SnapshotBuilder
{
    /**
     * @param  PlanConfig|null  $planOverride  piano diverso da quello del periodo (simulazioni e confronti)
     * @param  bool  $freshCareer  ignora le qualifiche già registrate e ricalcola la carriera da zero
     * @param  \DateTimeInterface|null  $cutoff  considera solo i dati fino a questo istante (incluso), se precedente alla fine del periodo
     */
    public static function build(Period $period, ?PlanConfig $planOverride = null, bool $freshCareer = false, ?\DateTimeInterface $cutoff = null): PeriodInput
    {
        $key = PeriodKey::parse($period->code);
        $plan = $planOverride ?? $period->planVersion->plan();
        $until = self::until($period, $cutoff);

        $nodes = Consultant::query()
            ->where('status', '!=', 'pending')
            ->whereRaw('coalesce(network_since, since) <= ?', [$until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')])
            ->orderBy('id')
            ->get()
            ->map(static fn (Consultant $c) => new Node(
                id: $c->id, sponsorId: $c->sponsor_id, since: $c->membershipSince(), status: $c->status,
                onboardingComplete: $c->onboarding_complete, bonusHold: $c->bonus_hold,
                rankCapCode: $c->rank_cap_code, name: $c->name,
                rankHoldUntil: $c->rank_hold_until?->format('Y-m-d'),
                previousRank: $c->previous_rank_code,
            ))->all();

        $dbMovements = PvMovement::query()
            ->where('period_id', $period->id)->where('status', 'confirmed')
            ->when($cutoff !== null, static fn ($q) => $q->where('event_at', '<=', $until))
            ->orderBy('id')->get();
        $customers = $plan->kosmos !== null ? self::customerIds($dbMovements->pluck('id')->all()) : [];
        $movements = $dbMovements->map(static fn (PvMovement $m) => self::movement($m, $customers[$m->id] ?? null))->all();
        $qualifying = self::qualifyingOrders($until, $plan);
        $carried = self::carriedOrders($until, $plan, $qualifying);
        $firstPurchase = $plan->kosmos !== null ? self::firstPurchases($until, $plan) : [];
        foreach ($carried as $id => $c) {
            // Bonus di Struttura: l'ordine fatto da cliente vale come primo cliente dal giorno della promozione
            $firstPurchase[(string) $id]['self:'.$id] = $c['from'];
        }

        $prior = self::prior($period, $key, $dbMovements->all());
        if ($freshCareer) {
            $prior = $prior->with(['achievedRanks' => [], 'personalPrOpening' => [], 'rankAwards' => [], 'heldRankAwards' => [], 'installmentsDue' => []]);
        }

        $coverage = self::customerCoverage($qualifying, $carried);

        $helps = $plan->kosmos !== null ? self::rankHelps($period, $until) : [];

        return new PeriodInput($key, $plan, $nodes, $movements, $prior, $firstPurchase, $coverage, $helps);
    }

    /** Fine dei dati considerati: la fine del periodo, o il taglio se è precedente. */
    private static function until(Period $period, ?\DateTimeInterface $cutoff): DateTimeImmutable
    {
        if ($cutoff === null) {
            return $period->ends_at;
        }
        $c = DateTimeImmutable::createFromInterface($cutoff)->setTimezone($period->ends_at->getTimezone());

        return $c < $period->ends_at ? $c : $period->ends_at;
    }

    /**
     * Agenti regalati validi nel periodo: partiti entro la fine dei dati considerati e non scaduti prima dell'inizio del mese.
     *
     * @return array<string, array<string, int>> incaricato => codice qualifica => quanti
     */
    private static function rankHelps(Period $period, \DateTimeInterface $until): array
    {
        $start = $period->starts_at->setTimezone('Europe/Rome')->format('Y-m-d');
        $out = [];
        foreach (RankHelp::query()->where('status', 'confirmed')->where('starts_at', '<=', $until)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $start))->orderBy('id')->get() as $h) {
            $out[(string) $h->consultant_id][$h->rank_code] = ($out[(string) $h->consultant_id][$h->rank_code] ?? 0) + $h->quantity;
        }

        return $out;
    }

    private static function movement(PvMovement $m, ?string $customerId = null): Movement
    {
        return new Movement(
            id: $m->id, ownerId: $m->consultant_id, kind: $m->kind, pv: Num::of($m->pv), cv: Num::of($m->cv),
            at: $m->event_at, reversesId: $m->reverses_movement_id, excluded: $m->excluded_from_bonus, customerId: $customerId,
            amountEur: $m->amount === null ? null : Num::of($m->amount), orderId: $m->order_id === null ? null : (string) $m->order_id,
            vapEur: $m->vap_amount === null ? null : Num::of($m->vap_amount), validityMonths: $m->validity_months === null ? null : (int) $m->validity_months,
            clientCount: $m->client_count === null ? null : (int) $m->client_count, makesClient: $m->makes_client ? true : null,
        );
    }

    /**
     * Cliente di ciascun movimento pvf: legato a un ordine (destinatario della riga, altrimenti chi ha ordinato) oppure indicato a mano
     * in un'assegnazione libera di punti (client_user_id).
     *
     * @param  list<int>  $movementIds
     * @return array<int, string>
     */
    private static function customerIds(array $movementIds): array
    {
        $out = [];
        foreach (array_chunk($movementIds, 500) as $chunk) {
            $rows = DB::table('pv_movements as pm')
                ->leftJoin('orders as o', 'o.id', '=', 'pm.order_id')
                ->leftJoin('order_items as oi', 'oi.id', '=', 'pm.order_item_id')
                ->whereIn('pm.id', $chunk)->where('pm.kind', 'pvf')
                ->whereRaw('coalesce(oi.recipient_user_id, o.buyer_user_id, pm.client_user_id) is not null')
                ->selectRaw('pm.id as id, coalesce(oi.recipient_user_id, o.buyer_user_id, pm.client_user_id) as customer')
                ->get();
            foreach ($rows as $r) {
                $out[(int) $r->id] = (string) $r->customer;
            }
        }

        return $out;
    }

    /**
     * Mesi in cui ogni cliente resta valido per l'incaricato (piano Incaricati), e quanti clienti vale: ogni ordine che rende cliente vale i mesi
     * e i clienti del suo prodotto (tra più righe, il valore più alto) a partire dal mese dell'ordine; un nuovo ordine ancora in corso
     * si somma alla scadenza. Le righe interamente rese non contano. Chi è diventato incaricato conta anche per sé con gli ordini
     * fatti da cliente ({@see carriedOrders}).
     *
     * @param  array<string, array<string, list<array{at: DateTimeImmutable, months: int, clients: int, placed: ?string}>>>  $qualifying
     * @param  array<int, array{from: DateTimeImmutable, month: int, orders: list<array{at: DateTimeImmutable, months: int, clients: int, placed: ?string}>}>  $carried
     * @return array<string, array<string, list<array{0:int,1:int,2:int}>>>
     */
    private static function customerCoverage(array $qualifying, array $carried): array
    {
        $out = [];
        foreach ($qualifying as $owner => $customers) {
            foreach ($customers as $customer => $valid) {
                $out[$owner][$customer] = KosmosCalculator::coverageIntervals($valid);
            }
        }
        foreach ($carried as $id => $c) {
            $out[(string) $id]['self:'.$id] = KosmosCalculator::carriedIntervals($c['orders'], $qualifying[(string) $id]['self:'.$id] ?? [], $c['month']);
        }

        return $out;
    }

    /**
     * Ordini fatti da cliente da chi poi è diventato incaricato (regola di Laura, 23/12/2026): l'incaricato di allora tiene il cliente
     * fino alla scadenza e lo stesso ordine vale anche per il nuovo incaricato, come cliente di sé stesso, per i mesi che restano.
     * Vale dalla promozione, mai prima di `lamess.carried_client_from` (i mesi già chiusi non cambiano), solo se l'ordine è ancora
     * valido e se l'acquisto proprio conta come cliente (K04). I punti assegnati a mano non sono ordini e restano di chi li ha avuti.
     *
     * @param  array<string, array<string, list<array{at: DateTimeImmutable, months: int, clients: int, placed: ?string}>>>  $qualifying  esito di qualifyingOrders
     * @return array<int, array{from: DateTimeImmutable, month: int, orders: list<array{at: DateTimeImmutable, months: int, clients: int, placed: ?string}>}> per id incaricato
     */
    public static function carriedOrders(\DateTimeInterface $endsAt, PlanConfig $plan, array $qualifying): array
    {
        if ($plan->kosmos === null || ! $plan->policies->is('kosmos_own_purchase_as_client', 'on')) {
            return [];
        }
        $byCustomer = [];
        foreach ($qualifying as $owner => $customers) {
            foreach ($customers as $customer => $orders) {
                if (! str_starts_with((string) $customer, 'self:')) {
                    $byCustomer[(int) $customer][(string) $owner] = $orders;
                }
            }
        }
        $rome = new \DateTimeZone('Europe/Rome');
        $start = new DateTimeImmutable((string) config('lamess.carried_client_from'), $rome);
        $out = [];
        foreach (array_chunk(array_keys($byCustomer), 500) as $chunk) {
            foreach (Consultant::query()->whereIn('user_id', $chunk)->where('status', '!=', 'pending')->orderBy('id')->get() as $c) {
                $from = max($c->membershipSince()->setTimezone($rome), $start);
                if ($from > $endsAt) {
                    continue;
                }
                $enrolled = $c->since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $orders = [];
                foreach ($byCustomer[(int) $c->user_id] as $owner => $list) {
                    foreach ($list as $o) {
                        if ($owner !== (string) $c->id && $o['placed'] !== null && $o['placed'] <= $enrolled) {
                            $orders[] = $o;
                        }
                    }
                }
                $month = KosmosCalculator::monthIndex($from);
                if (KosmosCalculator::carriedIntervals($orders, [], $month) !== []) {
                    $out[(int) $c->id] = ['from' => $from, 'month' => $month, 'orders' => $orders];
                }
            }
        }

        return $out;
    }

    /**
     * Ordini che rendono cliente (piano Incaricati) per incaricato e cliente, fino a una data: quando, per quanti mesi e quanti clienti valgono.
     * La chiave cliente è l'id utente; gli acquisti dell'incaricato per sé sono «self:{id incaricato}». «placed» è quando l'ordine è stato
     * fatto (UTC; null per i punti assegnati a mano). Se indicati, solo per quell'incaricato o solo gli ordini fatti da cliente da quell'utente.
     *
     * @return array<string, array<string, list<array{at: DateTimeImmutable, months: int, clients: int, placed: ?string}>>>
     */
    public static function qualifyingOrders(\DateTimeInterface $endsAt, PlanConfig $plan, ?string $ownerId = null, ?int $customerUserId = null): array
    {
        $cfg = $plan->kosmos;
        if ($cfg === null) {
            return [];
        }
        $rows = PvMovement::query()
            ->leftJoin('orders as o', 'o.id', '=', 'pv_movements.order_id')
            ->leftJoin('order_items as oi', 'oi.id', '=', 'pv_movements.order_item_id')
            ->where('pv_movements.status', 'confirmed')->where('pv_movements.pv', '>', 0)
            ->where('pv_movements.excluded_from_bonus', false)->where('pv_movements.event_at', '<=', $endsAt)
            ->when($ownerId !== null, fn ($q) => $q->where('pv_movements.consultant_id', $ownerId))
            ->when($customerUserId !== null, fn ($q) => $q->where('pv_movements.kind', 'pvf')->whereRaw('coalesce(oi.recipient_user_id, o.buyer_user_id, pv_movements.client_user_id) = ?', [$customerUserId]))
            ->where(fn ($q) => $q->whereNotNull('pv_movements.order_id')->orWhereNotNull('pv_movements.client_user_id'))
            ->where(fn ($q) => $q->whereNull('oi.id')->orWhereColumn('oi.qty_refunded', '<', 'oi.qty'))
            ->orderBy('pv_movements.event_at')->orderBy('pv_movements.id')
            ->selectRaw('pv_movements.id as movement_id, pv_movements.consultant_id, pv_movements.kind, pv_movements.event_at, pv_movements.order_id, pv_movements.pv, pv_movements.amount, pv_movements.validity_months, pv_movements.client_count, pv_movements.makes_client, o.created_at as placed, coalesce(oi.recipient_user_id, o.buyer_user_id, pv_movements.client_user_id) as customer')
            ->get();
        /** @var array<string, array<string, array<string, array{0:BigDecimal,1:DateTimeImmutable,2:int,3:int,4:bool,5:?string}>>> $orders */
        $orders = [];
        foreach ($rows as $r) {
            $key = $r->kind === 'pvf' ? (string) $r->customer : 'self:'.$r->consultant_id;
            $value = Num::money($r->amount !== null ? Num::of((string) $r->amount) : Num::of((string) $r->pv)->multipliedBy($plan->commissionBasePerPv));
            $months = max(1, (int) ($r->validity_months ?? 1));
            $clients = max(1, (int) ($r->client_count ?? 1));
            $orderKey = $r->order_id === null ? 'm:'.$r->movement_id : (string) $r->order_id;
            [$sum, $at, $maxMonths, $maxClients, $byProduct] = $orders[(string) $r->consultant_id][$key][$orderKey] ?? [Num::zero(), $r->event_at->toDateTimeImmutable(), 1, 1, false];
            $orders[(string) $r->consultant_id][$key][$orderKey] = [$sum->plus($value), $at, max($maxMonths, $months), max($maxClients, $clients), $byProduct || (bool) $r->makes_client, $r->placed === null ? null : (string) $r->placed];
        }
        $out = [];
        foreach ($orders as $owner => $customers) {
            foreach ($customers as $customer => $byOrder) {
                $valid = [];
                foreach ($byOrder as [$sum, $at, $months, $clients, $byProduct, $placed]) {
                    if ($cfg->orderQualifies($sum, $byProduct)) {
                        $valid[] = ['at' => $at, 'months' => $months, 'clients' => $clients, 'placed' => $placed];
                    }
                }
                if ($valid !== []) {
                    $out[$owner][$customer] = $valid;
                }
            }
        }

        return $out;
    }

    /**
     * Data del primo acquisto valido di ogni cliente per incaricato, fino alla fine del periodo (piano Incaricati).
     * Conta solo l'ordine che rende cliente (qualunque ordine oppure l'importo minimo del piano; le righe di un ordine si sommano).
     *
     * @return array<string, array<string, DateTimeImmutable>>
     */
    private static function firstPurchases(\DateTimeInterface $until, PlanConfig $plan): array
    {
        $rows = PvMovement::query()
            ->leftJoin('orders as o', 'o.id', '=', 'pv_movements.order_id')
            ->leftJoin('order_items as oi', 'oi.id', '=', 'pv_movements.order_item_id')
            ->where('pv_movements.status', 'confirmed')->where('pv_movements.kind', 'pvf')->where('pv_movements.pv', '>', 0)
            ->where('pv_movements.excluded_from_bonus', false)->where('pv_movements.event_at', '<=', $until)
            ->where(fn ($q) => $q->whereNotNull('pv_movements.order_id')->orWhereNotNull('pv_movements.client_user_id'))
            ->orderBy('pv_movements.event_at')->orderBy('pv_movements.id')
            ->selectRaw('pv_movements.id as movement_id, pv_movements.consultant_id, pv_movements.event_at, pv_movements.order_id, pv_movements.pv, pv_movements.amount, pv_movements.makes_client, coalesce(oi.recipient_user_id, o.buyer_user_id, pv_movements.client_user_id) as customer')
            ->get();
        $cfg = $plan->kosmos;
        /** @var array<string, array<string, array<string, array{0:BigDecimal,1:DateTimeImmutable}>>> $orders */
        $orders = [];
        foreach ($rows as $r) {
            $value = Num::money($r->amount !== null ? Num::of((string) $r->amount) : Num::of((string) $r->pv)->multipliedBy($plan->commissionBasePerPv));
            $orderKey = $r->order_id === null ? 'm:'.$r->movement_id : (string) $r->order_id;
            [$sum, $at, $byProduct] = $orders[(string) $r->consultant_id][(string) $r->customer][$orderKey] ?? [Num::zero(), $r->event_at->toDateTimeImmutable(), false];
            $orders[(string) $r->consultant_id][(string) $r->customer][$orderKey] = [$sum->plus($value), $at, $byProduct || (bool) $r->makes_client];
        }
        $out = [];
        foreach ($orders as $owner => $customers) {
            foreach ($customers as $customer => $byOrder) {
                foreach ($byOrder as [$sum, $at, $byProduct]) {
                    if ($cfg !== null && $cfg->orderQualifies($sum, $byProduct) && (! isset($out[$owner][$customer]) || $at < $out[$owner][$customer])) {
                        $out[$owner][$customer] = $at;
                    }
                }
            }
        }

        return $out;
    }

    /** @param list<PvMovement> $movements */
    private static function prior(Period $period, PeriodKey $key, array $movements): PriorState
    {
        // ultimo periodo chiuso precedente: PR di apertura, attività del mese precedente, prima soglia
        $last = Period::query()->where('status', Period::CLOSED)->where('code', '<', $period->code)
            ->orderByDesc('code')->first();
        $opening = $prevPts = $first = [];
        if ($last !== null && $last->official_run_id !== null) {
            foreach (ConsultantPeriodStat::where('run_id', $last->official_run_id)->cursor() as $s) {
                $id = (string) $s->consultant_id;
                $opening[$id] = Num::of($s->pr_closing);
                if ($last->code === $key->prev()->code()) {
                    $prevPts[$id] = Num::of($s->activity_points);
                }
                if ($s->first_activity_period !== null) {
                    $first[$id] = $s->first_activity_period;
                }
            }
        }

        // Le qualifiche «calcolate» scritte dal mese stesso (ricalcolo notturno) non fanno parte dello stato di partenza:
        // si ricalcolano ogni volta da zero, così un reso toglie anche la qualifica che non è più valida.
        $achieved = RankAchievement::query()
            ->where(fn ($q) => $q->whereNull('period_id')->orWhere('period_id', '!=', $period->id)->orWhere('source', '!=', 'calculated'))
            ->orderBy('id')->get()->map(static fn (RankAchievement $a) => new AchievedRank(
                $a->consultant_id, $a->rank_code, $a->achieved_at, $a->source,
            ))->all();

        $awards = RankAward::query()->pluck('award_key')->all();

        $held = RankAward::query()->where('status', 'held')->orderBy('id')->get()->map(static fn (RankAward $a) => new HeldRankAward(
            $a->award_key, $a->consultant_id, $a->rank_code, Num::of($a->amount), $a->achieved_period,
        ))->all();

        $due = RankBonusInstallment::query()->with('award')
            ->where('status', 'due')->where('due_period', $period->code)->orderBy('id')->get()
            ->map(static fn (RankBonusInstallment $i) => new InstallmentDue(
                $i->award->award_key, $i->award->consultant_id, $i->award->rank_code, $i->number, $i->of, Num::of($i->amount),
            ))->all();

        [$origMovements, $origLines] = self::originals($period, $movements);

        [$fsbMovements, $fsbAwards] = self::fastStart($period);

        return new PriorState(
            personalPrOpening: $opening, achievedRanks: $achieved, rankAwards: $awards, activityPointsPrev: $prevPts,
            firstActivityPeriod: $first, originalLines: $origLines, originalMovements: $origMovements,
            installmentsDue: $due, heldRankAwards: $held, fsbMovements: $fsbMovements, fsbAwards: $fsbAwards,
        );
    }

    /**
     * Fast Start Bonus: movimenti confermati precedenti al periodo (finestra di 210 giorni più margine)
     * e step già riconosciuti nei periodi chiusi.
     *
     * @return array{0:list<Movement>,1:list<string>}
     */
    private static function fastStart(Period $period): array
    {
        if (! $period->planVersion->plan()->fsbEnabled) {
            return [[], []];
        }
        $movements = PvMovement::query()
            ->where('status', 'confirmed')->where('excluded_from_bonus', false)
            ->where('event_at', '>=', $period->starts_at->subDays(220))->where('event_at', '<', $period->starts_at)
            ->orderBy('id')->get()->map(static fn (PvMovement $m) => self::movement($m))->all();

        $runIds = Period::query()->where('status', Period::CLOSED)->where('code', '<', $period->code)
            ->whereNotNull('official_run_id')->pluck('official_run_id')->all();
        $awards = [];
        if ($runIds !== []) {
            $keys = DB::table('commission_lines')->whereIn('run_id', $runIds)->where('bonus_type', 'fsb')
                ->where('engine_status', '!=', 'excluded')->pluck('line_key');
            foreach ($keys as $key) {
                $parts = explode(':', (string) $key); // fsb:{incaricato}:{step}
                if (count($parts) === 3) {
                    $awards[] = $parts[1].':'.$parts[2];
                }
            }
        }

        return [$movements, array_values(array_unique($awards))];
    }

    /**
     * Per i resi che riguardano movimenti di periodi chiusi: movimento originario e righe bloccate.
     *
     * @param  list<PvMovement>  $movements
     * @return array{0:array<string,Movement>,1:array<string,list<OriginalLine>>}
     */
    private static function originals(Period $period, array $movements): array
    {
        $ids = array_values(array_filter(array_map(static fn (PvMovement $m) => $m->reverses_movement_id, $movements)));
        if ($ids === []) {
            return [[], []];
        }
        $originals = PvMovement::query()->whereIn('id', $ids)->where('period_id', '!=', $period->id)
            ->with('period')->get()->filter(static fn (PvMovement $o) => $o->period->isClosed());
        $mov = $lines = [];
        foreach ($originals as $o) {
            $mov[(string) $o->id] = self::movement($o);
            $rows = DB::table('commission_lines')
                ->where('run_id', $o->period->official_run_id)->where('source_movement_id', $o->id)
                ->whereIn('bonus_type', ['direct', 'team'])->where('engine_status', '!=', 'excluded')
                ->orderBy('id')->get();
            $lines[(string) $o->id] = $rows->map(static fn ($r) => new OriginalLine(
                $r->line_key, $r->bonus_type, $r->beneficiary_id, self::dec($r->amount),
                $r->pct === null ? null : self::dec($r->pct), $o->period->code,
            ))->all();
        }

        return [$mov, $lines];
    }

    /** SQLite restituisce float per i DECIMAL: normalizza a stringa per non perdere precisione. */
    private static function dec(mixed $v): BigDecimal
    {
        return Num::of(is_float($v) ? number_format($v, 4, '.', '') : (string) $v);
    }
}
