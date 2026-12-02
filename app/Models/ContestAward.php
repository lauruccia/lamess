<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Premio di un contest maturato da un incaricato: calcolato, confermato dall'admin, accreditato in Tasca (pagato). */
class ContestAward extends Model
{
    /** Maturato ma non ancora pagabile: aspetta i mesi di qualifica mantenuta. */
    public const PROVISIONAL = 'provisional';

    public const CALCULATED = 'calculated';

    public const CONFIRMED = 'confirmed';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'reached_value' => 'decimal:2', 'explanation' => 'array',
            'calculated_at' => 'datetime', 'matures_at' => 'datetime', 'matured_at' => 'datetime', 'confirmed_at' => 'datetime', 'paid_at' => 'datetime', 'wallet_credited_at' => 'datetime',
        ];
    }

    public function contest(): BelongsTo
    {
        return $this->belongsTo(Contest::class);
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(Consultant::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
