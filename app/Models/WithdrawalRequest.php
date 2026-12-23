<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Richiesta di prelievo dal wallet (solo con modalità di pagamento «su richiesta»). */
class WithdrawalRequest extends Model
{
    protected $guarded = [];

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const PAID = 'paid';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'gross' => 'decimal:2', 'withholding' => 'decimal:2', 'inps' => 'decimal:2', 'fee' => 'decimal:2', 'net' => 'decimal:2',
            'requested_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime', 'paid_at' => 'immutable_datetime', 'due_by' => 'immutable_date:Y-m-d',
        ];
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(Consultant::class);
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }

    public function isKy(): bool
    {
        return $this->currency === WalletTransaction::KY;
    }

    /** Lordo con l'unità della richiesta («€ 120,00» o «120 KY»). */
    public function grossLabel(): string
    {
        return WalletTransaction::format($this->gross, (string) ($this->currency ?: WalletTransaction::EUR));
    }

    /** Avvio della Tasca, in UTC come le date salvate. */
    public static function tascaStart(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) config('lamess.tasca_started_on', '2026-10-16'), 'Europe/Rome')->utc();
    }

    /** Prelievo del sistema precedente: resta visibile, ma non impegna il saldo e non si lavora più. */
    public function isHistorical(): bool
    {
        return $this->requested_at !== null && $this->requested_at->lt(self::tascaStart());
    }

    /** Solo i prelievi richiesti dall'avvio della Tasca in poi. */
    public function scopeCurrent(Builder $query): void
    {
        $query->where('requested_at', '>=', self::tascaStart());
    }

    /** Ancora impegna il saldo: richiesto o approvato ma non ancora pagato, escluso lo storico. */
    public function reservesBalance(): bool
    {
        return ! $this->isHistorical() && in_array($this->status, [self::REQUESTED, self::APPROVED], true);
    }
}
