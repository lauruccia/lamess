<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Richiesta «Diventa Lamèss Point» inviata dalla pagina pubblica: il Consorzio ricontatta la persona e fa l'accordo. */
class LamessPointRequest extends Model
{
    /** @var array<string, string> */
    public const STATUS_LABELS = ['pending' => 'Da contattare', 'contacted' => 'Contattato', 'accepted' => 'Accordo fatto', 'rejected' => 'Non procede'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['privacy_at' => 'immutable_datetime'];
    }

    public function point(): BelongsTo
    {
        return $this->belongsTo(LamessPoint::class, 'lamess_point_id');
    }
}
