<?php

declare(strict_types=1);

namespace App\Domain\Contests;

use App\Models\Consultant;
use App\Models\Contest;
use App\Models\ContestAward;
use Illuminate\Support\Facades\Cache;

/** Avanzamento di un incaricato nei contest: a che punto è, cosa manca alla prossima soglia, che premi ha già maturato. */
final class ContestProgress
{
    /** Contest da mostrare: attivi, non finiti da più di 14 giorni. */
    private static function visible()
    {
        return Contest::where('active', true)->where('ends_at', '>=', now()->subDays(14))->orderBy('ends_at');
    }

    public static function hasAny(Consultant $c): bool
    {
        return self::visible()->exists() || ContestAward::where('consultant_id', $c->id)->where('status', '!=', ContestAward::CANCELLED)->exists();
    }

    /** Dati del contest per tutti gli incaricati, tenuti 5 minuti in cache (cambiano se il contest viene modificato). */
    private function metrics(Contest $contest): array
    {
        return Cache::remember('contest.metrics.'.$contest->id.'.'.$contest->updated_at?->timestamp, 300, fn () => app(ContestMetrics::class)->compute($contest));
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function for(Consultant $c): array
    {
        $out = [];
        $awards = ContestAward::where('consultant_id', $c->id)->where('status', '!=', ContestAward::CANCELLED)->get()->groupBy('contest_id');
        $contests = self::visible()->get();
        $withAwards = $awards->keys()->diff($contests->pluck('id'));
        if ($withAwards->isNotEmpty()) {
            $contests = $contests->concat(Contest::whereIn('id', $withAwards)->get());
        }
        foreach ($contests as $contest) {
            $m = $contest->active || $contest->ends_at >= now()->subDays(14) ? ($this->metrics($contest)[$c->id] ?? ['value' => '0', 'ranks' => []]) : ['value' => '0', 'ranks' => []];
            $isRank = $contest->goal_type === Contest::RANK;
            $money = $contest->goal_type === Contest::REVENUE;
            $value = (float) $m['value'];
            $tiers = [];
            foreach ($contest->tierList() as $t) {
                $reached = $isRank ? in_array($t['rank'], $m['ranks'], true) : $value >= (float) $t['threshold'];
                $tiers[] = $t + ['reached' => $reached, 'target' => $isRank ? null : (float) $t['threshold']];
            }
            $reachedCount = count(array_filter($tiers, fn ($t) => $t['reached']));
            $next = null;
            foreach ($tiers as $t) {
                if (! $t['reached']) {
                    $next = $t + ['missing' => $isRank ? null : max(0, $t['target'] - $value)];
                    break;
                }
            }
            $top = $isRank ? max(1, count($tiers)) : max(1.0, (float) end($tiers)['target']);
            $now = now();
            $out[] = [
                'contest' => $contest, 'money' => $money, 'is_rank' => $isRank, 'value' => $value, 'tiers' => $tiers, 'next' => $next,
                'pct' => (int) min(100, round(($isRank ? $reachedCount : $value) / $top * 100)),
                'state' => $contest->starts_at > $now ? 'upcoming' : ($contest->ends_at < $now ? 'ended' : 'running'),
                'days_left' => max(0, (int) ceil($now->diffInHours($contest->ends_at, false) / 24)),
                'earning' => $this->earning($contest, $tiers),
                'awards' => $awards->get($contest->id, collect()),
            ];
        }

        return $out;
    }

    /** Quanto spetta con le soglie già raggiunte (solo la più alta, oppure la somma). */
    private function earning(Contest $contest, array $tiers): float
    {
        $hit = array_values(array_filter($tiers, fn ($t) => $t['reached']));
        if ($hit === []) {
            return 0.0;
        }

        return $contest->tier_mode === Contest::CUMULATIVE ? array_sum(array_map(fn ($t) => (float) $t['amount'], $hit)) : (float) end($hit)['amount'];
    }

    /** Il contest in corso più avanti per l'incaricato, per il riquadro in Panoramica; null se non ce n'è o se qualcosa va storto. */
    public static function banner(Consultant $c): ?array
    {
        try {
            $running = array_values(array_filter(app(self::class)->for($c), fn ($i) => $i['state'] === 'running'));
            if ($running === []) {
                return null;
            }
            usort($running, fn ($a, $b) => $b['pct'] <=> $a['pct']);

            return ['item' => $running[0], 'count' => count($running)];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
