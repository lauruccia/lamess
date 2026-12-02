<?php

declare(strict_types=1);

namespace App\Domain\Contests;

use App\Models\Contest;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Calcolo immediato dei contest: viene chiamato quando succede qualcosa che può far maturare un premio
 * (ordine pagato, qualifica raggiunta, cliente assegnato, nuovo incaricato). Il premio nasce «da confermare» e gli admin vengono avvisati.
 * Sul web gira dopo la risposta all'utente; non blocca né rompe mai l'operazione che l'ha fatto scattare.
 */
final class ContestTrigger
{
    private static bool $queued = false;

    public static function fire(): void
    {
        if (self::$queued) {
            return;
        }
        try {
            if (! Contest::where('active', true)->exists()) {
                return;
            }
        } catch (Throwable) {
            return; // tabella non ancora creata
        }
        self::$queued = true;
        $run = static function (): void {
            self::$queued = false;

            try {
                app(ContestService::class)->calculateActive();
            } catch (Throwable $e) {
                Log::warning('Calcolo immediato dei contest non riuscito', ['errore' => $e->getMessage()]);
            }
        };
        app()->runningInConsole() ? $run() : app()->terminating($run);
    }
}
