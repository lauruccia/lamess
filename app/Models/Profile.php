<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Profile extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['birth_date' => 'immutable_date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isCompany(): bool
    {
        return $this->type === 'company';
    }

    /** Nome e cognome della persona: per un'azienda è il rappresentante legale. */
    public function personName(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /** Codice che identifica l'intestatario dell'incarico: codice fiscale o, per un'azienda che non l'ha indicato, partita IVA. */
    public function fiscalKey(): ?string
    {
        $key = filled($this->tax_code) ? $this->tax_code : ($this->isCompany() ? $this->vat_number : null);

        return filled($key) ? mb_strtoupper(trim((string) $key)) : null;
    }

    public function fullName(): string
    {
        return $this->isCompany() ? (string) $this->company_name : $this->personName();
    }
}
