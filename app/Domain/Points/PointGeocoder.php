<?php

declare(strict_types=1);

namespace App\Domain\Points;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trova latitudine e longitudine di un indirizzo con il servizio gratuito di OpenStreetMap (Nominatim).
 * Nessuna chiave. Regole d'uso di Nominatim: una richiesta alla volta e un User-Agent che identifichi il sito;
 * qui si chiama solo quando l'admin salva un Lamèss Point, quindi il traffico è minimo.
 * Se il servizio non risponde restituisce null: l'admin inserisce le coordinate a mano.
 */
final class PointGeocoder
{
    public const ENDPOINT = 'https://nominatim.openstreetmap.org/search';

    /** @return array{lat: float, lng: float}|null */
    public function locate(string $address, ?string $postcode, string $city, ?string $province, string $country): ?array
    {
        $query = implode(', ', array_filter([trim($address), trim(($postcode ?? '').' '.$city), $province], fn ($p) => filled($p)));
        if ($query === '') {
            return null;
        }
        try {
            $response = Http::withHeaders(['User-Agent' => 'LamessPortale/1.0 (+'.config('app.url').')', 'Accept-Language' => 'it'])
                ->timeout(8)
                ->get(self::ENDPOINT, ['format' => 'jsonv2', 'limit' => 1, 'q' => $query, 'countrycodes' => strtolower($country)]);
            $hit = $response->successful() ? ($response->json()[0] ?? null) : null;
        } catch (Throwable $e) {
            Log::warning('Lamèss Point: geocoding non riuscito', ['indirizzo' => $query, 'errore' => $e->getMessage()]);

            return null;
        }
        if (! is_array($hit) || ! is_numeric($hit['lat'] ?? null) || ! is_numeric($hit['lon'] ?? null)) {
            return null;
        }

        return ['lat' => round((float) $hit['lat'], 7), 'lng' => round((float) $hit['lon'], 7)];
    }
}
