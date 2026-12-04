<?php

declare(strict_types=1);

namespace App\Domain\Contests;

use App\Domain\Access\Roles;
use App\Domain\Orders\OrderService;
use App\Domain\Wallet\WalletService;
use App\Domain\Wallet\WithdrawalService;
use App\Models\Consultant;
use App\Models\Contest;
use App\Models\ContestAward;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Notifications\ContestAwardsToConfirm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Calcolo e pagamento dei premi dei contest. Il calcolo è ripetibile: non duplica mai un premio e non tocca quelli già confermati o pagati.
 * Un premio maturato non sparisce se poi il dato scende; l'admin può annullarlo finché non è accreditato.
 */
final class ContestService
{
    public function __construct(private readonly ContestMetrics $metrics, private readonly WalletService $wallet) {}

    /** Calcola i premi di un contest. @return array{new: int, updated: int, skipped: int} */
    public function calculate(Contest $contest, bool $force = false): array
    {
        $res = ['new' => 0, 'updated' => 0, 'skipped' => 0];
        if (! $force && ! $contest->acceptsCalculation()) {
            return $res;
        }
        $tiers = $contest->tierList();
        if ($tiers === []) {
            return $res;
        }
        $active = Consultant::withoutGlobalScopes()->where('status', 'active')->pluck('id')->flip();
        $now = now();
        $created = collect();

        foreach ($this->metrics->compute($contest) as $cid => $m) {
            if (! isset($active[$cid])) {
                $res['skipped']++;

                continue;
            }
            foreach ($this->reached($contest, $tiers, $m) as $tier) {
                $award = ContestAward::firstOrNew(['contest_id' => $contest->id, 'consultant_id' => $cid, 'tier_key' => $tier['key']]);
                if ($award->exists && $award->status !== ContestAward::CALCULATED) {
                    $res['skipped']++;

                    continue;
                }
                $isNew = ! $award->exists;
                $award->fill([
                    'tier_label' => $tier['label'], 'reached_value' => $m['value'], 'amount' => $tier['amount'], 'calculated_at' => $now,
                    'explanation' => ['goal' => $contest->goal_type, 'value' => $m['value'], 'tier' => $tier['key'], 'period' => [$contest->starts_at->toDateTimeString(), $contest->ends_at->toDateTimeString()]],
                ]);
                $award->status = ContestAward::CALCULATED;
                if ($isNew && $contest->needsMaturity()) {
                    $since = isset($m['since'][$tier['rank']]) ? CarbonImmutable::parse($m['since'][$tier['rank']]) : CarbonImmutable::now()->addMonth()->startOfMonth();
                    $award->status = ContestAward::PROVISIONAL;
                    $award->matures_at = $since->addMonths((int) $contest->payout_after_months);
                    $award->explanation = ($award->explanation ?? []) + ['since' => $since->toDateString(), 'rank' => $tier['rank'], 'months' => (int) $contest->payout_after_months, 'anchor' => $m['anchor'][$tier['rank']] ?? null];
                }
                $award->save();
                $res[$isNew ? 'new' : 'updated']++;
                if ($isNew) {
                    $created->push($award);
                }
            }
        }
        $this->notifyAdmins($contest, $created->where('status', ContestAward::CALCULATED), false);
        $this->notifyAdmins($contest, $created->where('status', ContestAward::PROVISIONAL), true);

        return $res;
    }

    /** Avvisa gli admin dei premi nuovi da confermare; non blocca mai il calcolo. */
    private function notifyAdmins(Contest $contest, Collection $awards, bool $provisional = false): void
    {
        if ($awards->isEmpty() || ! config('lamess.mail_enabled')) {
            return;
        }

        try {
            // sempre tutti gli admin e i super admin, più l'eventuale elenco degli avvisi ordini
            $to = collect(User::role([Roles::ADMIN, Roles::SUPER_ADMIN])->whereNotNull('email')->pluck('email'))
                ->merge(OrderService::mailList('lamess.orders.admin_mail_to'))->map(fn ($e) => strtolower(trim((string) $e)))->filter()->unique()->values()->all();
            if ($to !== []) {
                Notification::route('mail', $to)->notify(new ContestAwardsToConfirm($contest, $awards->values(), $provisional));
            }
        } catch (\Throwable $e) {
            Log::warning('Avviso premi contest agli admin non inviato', ['errore' => $e->getMessage()]);
        }
    }

    /**
     * Soglie raggiunte da un incaricato.
     *
     * @param  list<array{key: string, label: string, amount: string, threshold: ?string, rank: ?string}>  $tiers
     * @param  array{value: string, ranks: list<string>}  $m
     * @return list<array{key: string, label: string, amount: string, threshold: ?string, rank: ?string}>
     */
    private function reached(Contest $contest, array $tiers, array $m): array
    {
        $hit = array_values(array_filter($tiers, fn (array $t) => $contest->goal_type === Contest::RANK
            ? in_array($t['rank'], $m['ranks'], true)
            : (float) $m['value'] >= (float) $t['threshold']));

        return $contest->tier_mode === Contest::CUMULATIVE || $hit === [] ? $hit : [end($hit)];
    }

    /** Premio in ordine di soglia: con «solo la più alta» un premio già calcolato di una soglia inferiore viene annullato quando ne scatta una superiore. */
    public function confirm(ContestAward $award, ?User $by = null, bool $credit = true): ContestAward
    {
        if ($award->status !== ContestAward::CALCULATED) {
            throw new RuntimeException($award->status === ContestAward::PROVISIONAL ? 'Il premio è provvisorio: si può confermare dopo i mesi di qualifica mantenuta.' : 'Il premio non è più da confermare.');
        }
        $award->forceFill(['status' => ContestAward::CONFIRMED, 'confirmed_at' => now(), 'confirmed_by' => $by?->id])->save();

        return $credit ? $this->creditToTasca($award->refresh()) : $award;
    }

    /**
     * Accredita in Tasca (se attiva), nella valuta del contest: € (prelevabili e +25% sugli acquisti, come i compensi) oppure KY
     * (saldo KMoney separato, prelevabile con «Segna come pagato» dell'admin). Altrimenti resta confermato, da pagare a mano.
     */
    public function creditToTasca(ContestAward $award): ContestAward
    {
        if ($award->status !== ContestAward::CONFIRMED || $award->wallet_credited_at !== null) {
            return $award;
        }
        if (! WithdrawalService::enabled()) {
            return $award;
        }

        return DB::transaction(function () use ($award): ContestAward {
            $locked = ContestAward::whereKey($award->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== ContestAward::CONFIRMED || $locked->wallet_credited_at !== null) {
                return $award;
            }
            $consultant = Consultant::withoutGlobalScopes()->findOrFail($locked->consultant_id);
            $contest = Contest::query()->whereKey($locked->contest_id)->first(['id', 'name', 'display_unit']);
            $name = (string) $contest?->name;
            $currency = $contest?->display_unit === 'ky' ? WalletTransaction::KY : WalletTransaction::EUR;
            $this->wallet->post($consultant, 'contest_award', (string) $locked->amount, 'Premio contest «'.$name.'» — '.$locked->tier_label, ['currency' => $currency]);
            $locked->forceFill(['status' => ContestAward::PAID, 'paid_at' => now(), 'wallet_credited_at' => now()])->save();

            return $locked;
        });
    }

    /** Segna come pagato un premio confermato che non passa dalla Tasca (pagamento fatto a mano). */
    public function markPaid(ContestAward $award, ?string $reference = null): ContestAward
    {
        if ($award->status !== ContestAward::CONFIRMED) {
            throw new RuntimeException('Si può segnare come pagato solo un premio confermato.');
        }
        $award->forceFill(['status' => ContestAward::PAID, 'paid_at' => now(), 'payment_reference' => $reference])->save();

        return $award;
    }

    /** Annulla un premio non ancora pagato. */
    public function cancel(ContestAward $award, ?string $note = null): ContestAward
    {
        if (! in_array($award->status, [ContestAward::PROVISIONAL, ContestAward::CALCULATED, ContestAward::CONFIRMED], true) || $award->wallet_credited_at !== null) {
            throw new RuntimeException('Un premio già pagato non si annulla.');
        }
        $award->forceFill(['status' => ContestAward::CANCELLED, 'note' => $note])->save();

        return $award;
    }

    /**
     * Premi provvisori: dopo N mesi chiusi di qualifica mantenuta o incrementata diventano «da confermare» (e gli admin sono avvisati);
     * se in uno di quei mesi la qualifica era più bassa decadono. Un contest spento li lascia in attesa.
     *
     * @return array{matured: int, lost: int}
     */
    public function matureProvisional(): array
    {
        $out = ['matured' => 0, 'lost' => 0];
        $byContest = [];
        foreach (ContestAward::where('status', ContestAward::PROVISIONAL)->with('contest')->get() as $a) {
            $c = $a->contest;
            if ($c === null || ! $c->active) {
                continue;
            }
            $state = $this->metrics->maintenance($c, (int) $a->consultant_id, (string) ($a->explanation['rank'] ?? ''), $a->explanation['since'] ?? null, $a->explanation['anchor'] ?? null);
            if ($state === 'ok') {
                $a->forceFill(['status' => ContestAward::CALCULATED, 'matured_at' => now(), 'calculated_at' => now()])->save();
                $byContest[$c->id][] = $a;
                $out['matured']++;
            } elseif ($state === 'lost') {
                $a->forceFill(['status' => ContestAward::CANCELLED, 'note' => 'Qualifica non mantenuta per '.(int) $c->payout_after_months.' mesi'])->save();
                $out['lost']++;
            }
        }
        foreach ($byContest as $list) {
            $this->notifyAdmins($list[0]->contest, collect($list), false);
        }

        return $out;
    }

    /** Calcola tutti i contest attivi (lo chiama la pianificazione oraria). @return array{contests: int, new: int} */
    public function calculateActive(): array
    {
        $out = ['contests' => 0, 'new' => 0];
        $this->matureProvisional();
        foreach (Contest::where('active', true)->get() as $c) {
            if (! $c->acceptsCalculation()) {
                continue;
            }
            $out['contests']++;
            $out['new'] += $this->calculate($c)['new'];
        }

        return $out;
    }

    /** Copia un contest come bozza spenta, con le date spostate dopo la fine dell'originale. */
    public function duplicate(Contest $c): Contest
    {
        $len = $c->starts_at->diffInSeconds($c->ends_at);
        $copy = $c->replicate(['created_at', 'updated_at']);
        $copy->name = $c->name.' (copia)';
        $copy->active = false;
        $copy->starts_at = $c->ends_at->addDay()->startOfDay();
        $copy->ends_at = $copy->starts_at->addSeconds((int) $len);

        $copy->save();

        return $copy;
    }
}
