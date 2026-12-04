<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Movimento del wallet provvigionale: il saldo è sempre la somma dei movimenti. */
class WalletTransaction extends Model
{
    protected $guarded = [];

    public const EUR = 'eur';

    public const KY = 'ky';

    /** Valute della Tasca: euro e KMoney (1 KY = 1 €). I saldi sono separati. */
    public const CURRENCIES = [self::EUR, self::KY];

    /** @var array<string, string> */
    public const TYPES = [
        'commission_credit' => 'Provvigioni accreditate', 'clawback' => 'Recupero (storni)', 'withdrawal' => 'Prelievo', 'transfer_fee' => 'Commissione bonifico',
        'withholding_tax' => 'Ritenuta d\'acconto', 'inps' => 'Contributo INPS (quota incaricato)', 'structure_bonus' => 'Bonus di Struttura', 'contest_award' => 'Premio contest', 'manual_adjustment' => 'Rettifica manuale', 'heir_liquidation' => 'Liquidazione agli eredi',
        'purchase_debit' => 'Acquisto pagato con i compensi', 'purchase_release' => 'Ordine annullato: compensi restituiti', 'purchase_refund' => 'Reso: compensi restituiti (solo per acquisti)',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'balance_after' => 'decimal:2'];
    }

    /** Importo con l'unità: «€ 120,00» oppure «120 KY». */
    public static function format(mixed $amount, string $currency): string
    {
        return $currency === self::KY ? \App\Support\Money::ky($amount).' KY' : '€ '.\App\Support\Money::eur($amount);
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(Consultant::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }
}
