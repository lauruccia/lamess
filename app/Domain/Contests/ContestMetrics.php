<?php

declare(strict_types=1);

namespace App\Domain\Contests;

use App\Domain\Career\RankPalette;
use App\Domain\Engine\Support\Num;
use App\Models\Consultant;
use App\Models\Contest;
use App\Models\Order;
use App\Models\RankAchievement;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Quanto ha fatto ogni incaricato dentro il periodo di un contest. Legge i dati veri (ordini pagati, rete, qualifiche) e non scrive nulla.
 *
 * Un ordine conta per l'incaricato che lo ha «a suo nome» (beneficiario) o, se manca, per quello assegnato al cliente.
 * Contano gli ordini pagati (anche spediti o consegnati; quelli rimborsati del tutto no) con data di pagamento dentro il periodo.
 */
final class ContestMetrics
{
    /**
     * @return array<int, array{value: string, ranks: list<string>}> per id incaricato; chi non ha fatto nulla non compare
     */
    public function compute(Contest $contest): array
    {
        return match ($contest->goal_type) {
            Contest::NEW_CUSTOMERS => $this->newCustomers($contest),
            Contest::REVENUE => $this->revenue($contest),
            Contest::NEW_TEAM => $this->newTeam($contest),
            Contest::RANK => $this->ranks($contest),
            default => [],
        };
    }

    /** Ordini pagati con l'incaricato a cui contano. */
    private function paidOrders()
    {
        return DB::table('orders as o')
            ->leftJoin('customers as cu', 'cu.user_id', '=', 'o.buyer_user_id')
            ->whereNotNull('o.paid_at')->whereIn('o.status', Order::PAID_STATES)
            ->selectRaw('o.id, o.buyer_user_id, o.buyer_type, o.paid_at, o.subtotal_net, o.total, COALESCE(o.beneficiary_consultant_id, cu.assigned_consultant_id) as cid');
    }

    /** Un cliente è «nuovo» se il suo primo ordine pagato in assoluto cade nel periodo (ed è almeno il minimo, se c'è). */
    private function newCustomers(Contest $c): array
    {
        $min = $c->min_order === null ? null : Num::of((string) $c->min_order);
        $first = [];
        foreach ($this->paidOrders()->where('o.buyer_type', 'customer')->where('o.paid_at', '<=', $c->ends_at->toDateTimeString())->orderBy('o.paid_at')->orderBy('o.id')->get() as $o) {
            $first[$o->buyer_user_id] ??= $o;
        }
        $out = [];
        foreach ($first as $o) {
            if ($o->cid === null || $o->paid_at < $c->starts_at->toDateTimeString()) {
                continue;
            }
            if ($min !== null && Num::of((string) $o->total)->isLessThan($min)) {
                continue;
            }
            $out[(int) $o->cid] = ['value' => (string) (((int) ($out[(int) $o->cid]['value'] ?? 0)) + 1), 'ranks' => []];
        }

        return $out;
    }

    /** Somma degli imponibili (IVA esclusa, spedizione esclusa) degli ordini del periodo; con «tutta la rete» si somma anche a chi sta sopra. */
    private function revenue(Contest $c): array
    {
        $sums = [];
        $parent = $c->scope === 'team' ? Consultant::withoutGlobalScopes()->pluck('sponsor_id', 'id')->all() : [];
        $orders = $this->paidOrders()->whereBetween('o.paid_at', [$c->starts_at->toDateTimeString(), $c->ends_at->toDateTimeString()])->get();
        foreach ($orders as $o) {
            if ($o->cid === null) {
                continue;
            }
            $net = Num::of((string) $o->subtotal_net);
            $id = (int) $o->cid;
            $guard = 0;
            while ($id !== 0 && $guard++ < 200) {
                $sums[$id] = ($sums[$id] ?? BigDecimal::zero())->plus($net);
                $id = $c->scope === 'team' ? (int) ($parent[$id] ?? 0) : 0;
            }
        }
        $out = [];
        foreach ($sums as $id => $sum) {
            $out[$id] = ['value' => (string) Num::money($sum), 'ranks' => []];
        }

        return $out;
    }

    /** Incaricati attivi entrati nella rete nel periodo, per sponsor diretto. */
    private function newTeam(Contest $c): array
    {
        $rows = Consultant::withoutGlobalScopes()->where('status', 'active')->whereNotNull('sponsor_id')
            ->whereRaw('COALESCE(network_since, since) BETWEEN ? AND ?', [$c->starts_at->toDateTimeString(), $c->ends_at->toDateTimeString()])
            ->selectRaw('sponsor_id, COUNT(*) as n')->groupBy('sponsor_id')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->sponsor_id] = ['value' => (string) $r->n, 'ranks' => []];
        }

        return $out;
    }

    /**
     * Qualifiche che contano per il contest.
     * «Nuove»: raggiunte nel periodo. Le qualifiche forzate a mano o garantite (importazione) contano solo se il contest le include.
     * «Mantenimento»: vedi holdRanks().
     */
    private function ranks(Contest $c): array
    {
        if ($c->rank_mode === 'hold') {
            return $this->holdRanks($c);
        }
        if ($c->rank_mode === 'earned') {
            return $this->earnedRanks($c);
        }

        $out = [];
        $q = RankAchievement::whereBetween('achieved_at', [$c->starts_at->toDateTimeString(), $c->ends_at->toDateTimeString()]);
        if (! $c->include_granted) {
            $q->where('source', 'calculated');
        }
        foreach ($q->get(['consultant_id', 'rank_code', 'effective_from']) as $r) {
            $id = (int) $r->consultant_id;
            $out[$id] ??= ['value' => '0', 'ranks' => []];
            $out[$id]['ranks'][] = strtoupper((string) $r->rank_code);
            $out[$id]['since'][strtoupper((string) $r->rank_code)] = $r->effective_from?->toDateString();
            $out[$id]['value'] = (string) count($out[$id]['ranks']);
        }

        return $out;
    }

    /**
     * Mantenimento: l'incaricato aveva già la qualifica nell'ultimo mese chiuso prima del contest e per X mesi chiusi
     * (gli ultimi X, oppure i primi X dall'inizio del contest) l'ha avuta con i requisiti del piano (rango «raggiunto»).
     * Con «includi garantite» basta la qualifica in vigore, anche se tenuta con «mantieni fino al».
     */
    private function holdRanks(Contest $c): array
    {
        $order = array_flip(array_map(fn (array $r) => strtoupper($r['code']), RankPalette::forPlan()));
        $months = max(1, (int) $c->hold_months);
        $field = $c->include_granted ? 'effective_rank' : 'achieved_rank';
        $end = min(now(), $c->ends_at);

        $periods = DB::table('periods')->where('status', 'closed')->where('ends_at', '<=', $end->toDateTimeString())->orderBy('starts_at')->get(['id', 'starts_at', 'ends_at']);
        $before = $periods->filter(fn ($p) => $p->ends_at <= $c->starts_at->toDateTimeString())->last();
        $window = $c->hold_from === 'start'
            ? $periods->filter(fn ($p) => $p->starts_at >= $c->starts_at->toDateTimeString())->values()->take($months)
            : $periods->values()->slice(-$months)->values();
        if ($before === null || $window->count() < $months) {
            return [];
        }

        $stats = DB::table('consultant_period_stats as s')->join('periods as p', 'p.id', '=', 's.period_id')
            ->whereIn('s.period_id', $window->pluck('id')->push($before->id)->all())
            ->whereRaw('s.run_id = coalesce(p.official_run_id, (select max(r.id) from calculation_runs r where r.period_id = p.id and r.status = ?))', ['completed'])
            ->get(['s.consultant_id', 's.period_id', 's.achieved_rank', 's.effective_rank']);

        $idx = fn (?string $code) => $order[strtoupper((string) $code)] ?? -1;
        $out = [];
        foreach ($stats->groupBy('consultant_id') as $id => $rows) {
            $byPeriod = $rows->keyBy('period_id');
            $had = $idx($byPeriod[$before->id]->effective_rank ?? null);
            foreach ($order as $code => $i) {
                if ($had < $i) {
                    continue;
                }
                if ($window->every(fn ($p) => $idx($byPeriod[$p->id]->{$field} ?? null) >= $i)) {
                    $out[(int) $id]['ranks'][] = $code;
                }
            }
            if (isset($out[(int) $id])) {
                $out[(int) $id]['value'] = (string) count($out[(int) $id]['ranks']);
            }
        }

        return $out;
    }

    /**
     * «Raggiungono i requisiti»: conta la qualifica che l'incaricato ha per i requisiti veri del mese (clienti, struttura…),
     * non quella tenuta sulla carta dall'importazione o da «mantieni qualifica». Vale il primo mese del contest in cui li raggiunge,
     * purché non li avesse già prima dell'inizio.
     */
    private function earnedRanks(Contest $c): array
    {
        $order = array_flip(array_map(fn (array $r) => strtoupper($r['code']), RankPalette::forPlan()));
        $wanted = array_values(array_unique(array_filter(array_map(fn (array $t) => $t['rank'], $c->tierList()))));
        if ($wanted === []) {
            return [];
        }
        $from = $c->starts_at->toDateTimeString();
        $to = $c->ends_at->toDateTimeString();
        $periods = DB::table('periods')->where('starts_at', '<=', $to)->where('ends_at', '>', $from)->orderBy('starts_at')->get(['id', 'starts_at']);
        $before = DB::table('periods')->where('ends_at', '<=', $from)->orderByDesc('starts_at')->first(['id']);
        $ids = $periods->pluck('id')->when($before, fn ($x) => $x->push($before->id))->all();
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('consultant_period_stats as s')->join('periods as p', 'p.id', '=', 's.period_id')
            ->whereIn('s.period_id', $ids)->whereNotNull('s.requirements_rank')
            ->whereRaw('s.run_id = coalesce(p.official_run_id, (select max(r.id) from calculation_runs r where r.period_id = p.id and r.status = ?))', ['completed'])
            ->get(['s.consultant_id', 's.period_id', 's.requirements_rank']);
        $idx = fn (?string $code) => $order[strtoupper((string) $code)] ?? -1;
        $already = RankAchievement::where('source', 'calculated')->where('achieved_at', '<', $from)->whereIn('rank_code', $wanted)->get(['consultant_id', 'rank_code'])
            ->map(fn ($a) => $a->consultant_id.'|'.strtoupper($a->rank_code))->flip();

        $out = [];
        foreach ($rows->groupBy('consultant_id') as $cid => $list) {
            $byPeriod = $list->keyBy('period_id');
            foreach ($wanted as $code) {
                $need = $idx($code);
                if ($need < 0 || isset($already[$cid.'|'.strtoupper($code)]) || ($before && isset($byPeriod[$before->id]) && $idx($byPeriod[$before->id]->requirements_rank) >= $need)) {
                    continue;
                }
                foreach ($periods as $p) {
                    if (isset($byPeriod[$p->id]) && $idx($byPeriod[$p->id]->requirements_rank) >= $need) {
                        $start = CarbonImmutable::parse($p->starts_at)->startOfMonth();
                        $out[(int) $cid]['ranks'][] = strtoupper($code);
                        $out[(int) $cid]['since'][strtoupper($code)] = $start->addMonth()->toDateString();
                        $out[(int) $cid]['anchor'][strtoupper($code)] = $start->toDateString();
                        break;
                    }
                }
            }
            if (isset($out[(int) $cid])) {
                $out[(int) $cid]['value'] = (string) count($out[(int) $cid]['ranks']);
            }
        }

        return $out;
    }

    /**
     * Qualifica mantenuta (o incrementata) dopo averla ottenuta: guarda i primi N mesi chiusi dal giorno in cui è in vigore.
     * «ok» se tutti e N rispettano il rango, «pending» se mancano mesi chiusi, «lost» se in uno la qualifica era più bassa.
     */
    public function maintenance(Contest $c, int $consultantId, string $rankCode, ?string $since, ?string $anchor = null): string
    {
        $order = array_flip(array_map(fn (array $r) => strtoupper($r['code']), RankPalette::forPlan()));
        $need = $order[strtoupper($rankCode)] ?? null;
        $months = max(1, (int) $c->payout_after_months);
        if ($need === null || $since === null) {
            return 'pending';
        }
        $earned = $c->rank_mode === 'earned';
        $field = $earned ? 'requirements_rank' : ($c->include_granted ? 'effective_rank' : 'achieved_rank');
        $periods = DB::table('periods')->where('status', 'closed')->where('starts_at', '>=', $since.' 00:00:00')->orderBy('starts_at')->limit($months)->get(['id', 'starts_at']);
        $anchorPeriod = $anchor ? DB::table('periods')->where('status', 'closed')->where('starts_at', '>=', $anchor.' 00:00:00')->where('starts_at', '<', $since.' 00:00:00')->first(['id', 'starts_at']) : null;
        if ($anchorPeriod) {
            $periods->prepend($anchorPeriod);
        }
        if ($periods->isEmpty()) {
            return 'pending';
        }
        $rows = DB::table('consultant_period_stats as s')->join('periods as p', 'p.id', '=', 's.period_id')
            ->where('s.consultant_id', $consultantId)->whereIn('s.period_id', $periods->pluck('id')->all())
            ->whereRaw('s.run_id = coalesce(p.official_run_id, (select max(r.id) from calculation_runs r where r.period_id = p.id and r.status = ?))', ['completed'])
            ->get(['s.period_id', 's.'.$field.' as rank'])->keyBy('period_id');
        foreach ($periods as $p) {
            $rank = $rows[$p->id]->rank ?? null;
            if ($rank === null && $earned) {
                return 'pending'; // mese calcolato prima che esistesse il dato: non si decide
            }
            if (($order[strtoupper((string) $rank)] ?? -1) < $need) {
                return 'lost';
            }
        }

        return $periods->count() - ($anchorPeriod ? 1 : 0) >= $months ? 'ok' : 'pending';
    }
}
