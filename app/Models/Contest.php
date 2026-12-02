<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Career\RankPalette;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Contest (bonus temporaneo): un obiettivo da raggiungere in un periodo, con uno o più premi a soglia. */
class Contest extends Model
{
    public const RANK = 'rank';

    public const NEW_CUSTOMERS = 'new_customers';

    public const REVENUE = 'revenue';

    public const NEW_TEAM = 'new_team';

    /** @var array<string, string> */
    public const GOALS = [
        self::RANK => 'Raggiungere una qualifica',
        self::NEW_CUSTOMERS => 'Acquisire nuovi clienti',
        self::REVENUE => 'Fatturato nel periodo',
        self::NEW_TEAM => 'Portare nuovi incaricati nel team',
    ];

    /** @var array<string, string> */
    public const SCOPES = ['direct' => 'Solo i suoi clienti e i suoi acquisti', 'team' => 'Tutta la sua rete (lui e chi sta sotto)'];

    /** @var array<string, string> */
    public const UNITS = ['eur' => 'Euro (€)', 'ky' => 'KMoney (KY)'];

    /** @var array<string, string> */
    public const RANK_MODES = ['earned' => 'Raggiungono i requisiti della qualifica (anche se hanno già una qualifica importata)', 'new' => 'Nuove qualifiche assegnate nel periodo', 'hold' => 'Mantengono una qualifica già acquisita'];

    /** @var array<string, string> */
    public const HOLD_FROM = ['achieved' => 'Da quando l\'hanno ottenuta', 'start' => 'Dall\'inizio del contest'];

    public const HIGHEST = 'highest';

    public const CUMULATIVE = 'cumulative';

    /** @var array<string, string> */
    public const TIER_MODES = [self::HIGHEST => 'Solo la soglia più alta raggiunta', self::CUMULATIVE => 'Si sommano i premi di tutte le soglie raggiunte'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tiers' => 'array', 'active' => 'boolean', 'min_order' => 'decimal:2',
            'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime',
        ];
    }

    public function awards(): HasMany
    {
        return $this->hasMany(ContestAward::class);
    }

    /** Importo di un premio come lo vede l'utente: «€ 150,00» oppure «150 KY» (1 KY = 1 €). */
    /** Premio provvisorio subito, pagabile dopo N mesi di qualifica mantenuta o incrementata. */
    public function needsMaturity(): bool
    {
        return $this->goal_type === self::RANK && $this->rank_mode !== 'hold' && (int) $this->payout_after_months > 0;
    }

    public function money(mixed $v): string
    {
        return $this->display_unit === 'ky' ? Money::ky($v).' KY' : '€ '.Money::eur($v);
    }

    public function goalLabel(): string
    {
        return self::GOALS[$this->goal_type] ?? (string) $this->goal_type;
    }

    /** Unità della soglia, per i testi: «clienti», «€ di fatturato», «incaricati». */
    public function unit(): string
    {
        return match ($this->goal_type) {
            self::NEW_CUSTOMERS => 'nuovi clienti', self::REVENUE => '€ di fatturato (IVA esclusa)', self::NEW_TEAM => 'nuovi incaricati', default => 'qualifica',
        };
    }

    /**
     * Soglie in ordine crescente: per i numeri dal più piccolo al più grande, per le qualifiche dalla più bassa alla più alta del piano.
     *
     * @return list<array{key: string, label: string, amount: string, threshold: ?string, rank: ?string}>
     */
    public function tierList(): array
    {
        $out = [];
        foreach ((array) $this->tiers as $t) {
            $amount = number_format((float) ($t['amount'] ?? 0), 2, '.', '');
            if ((float) $amount <= 0) {
                continue;
            }
            if ($this->goal_type === self::RANK) {
                $rank = strtoupper(trim((string) ($t['rank'] ?? '')));
                if ($rank === '') {
                    continue;
                }
                $out[] = ['key' => $rank, 'label' => trim((string) ($t['label'] ?? '')) ?: RankPalette::label($rank), 'amount' => $amount, 'threshold' => null, 'rank' => $rank];

                continue;
            }
            $threshold = (float) ($t['threshold'] ?? 0);
            if ($threshold <= 0) {
                continue;
            }
            $key = rtrim(rtrim(number_format($threshold, 2, '.', ''), '0'), '.');
            $out[] = ['key' => $key, 'label' => trim((string) ($t['label'] ?? '')) ?: ($key.' '.$this->unit()), 'amount' => $amount, 'threshold' => $key, 'rank' => null];
        }
        if ($this->goal_type === self::RANK) {
            $order = array_flip(array_column(RankPalette::forPlan(), 'code'));
            usort($out, static fn (array $a, array $b) => ($order[$a['key']] ?? 999) <=> ($order[$b['key']] ?? 999));
        } else {
            usort($out, static fn (array $a, array $b) => (float) $a['threshold'] <=> (float) $b['threshold']);
        }

        return $out;
    }

    /** Il contest assegna premi adesso: attivo, già iniziato e non oltre 3 giorni dopo la fine (per i pagamenti arrivati all'ultimo). */
    public function acceptsCalculation(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $this->active && $this->starts_at <= $now && $now <= $this->ends_at->addDays(3);
    }

    public function statusLabel(?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        if (! $this->active) {
            return 'Disattivato';
        }

        return match (true) {
            $now < $this->starts_at => 'Programmato',
            $now > $this->ends_at => 'Terminato',
            default => 'In corso',
        };
    }
}
