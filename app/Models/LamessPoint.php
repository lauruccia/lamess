<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lamèss Point: locale dove il prodotto si acquista sul posto. L'admin lo inserisce dal back-office e, se attivo
 * e con le coordinate, compare sulla mappa pubblica /lamess-point. L'incaricato collegato resta un dato interno.
 */
class LamessPoint extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'latitude' => 'float', 'longitude' => 'float', 'sort_order' => 'integer'];
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(Consultant::class);
    }

    /** Visibili sulla mappa: attivi e con le coordinate. */
    public function scopeOnMap(Builder $query): Builder
    {
        return $query->where('active', true)->whereNotNull('latitude')->whereNotNull('longitude');
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /** Indirizzo su una riga, usato per il geocoding e per la scheda pubblica. */
    public function fullAddress(): string
    {
        $city = trim(($this->postcode ? $this->postcode.' ' : '').$this->city.($this->province ? ' ('.$this->province.')' : ''));

        return trim($this->address.', '.$city, ', ');
    }

    public function photoUrl(): ?string
    {
        return filled($this->photo_path) ? '/media/'.$this->photo_path : null;
    }
}
