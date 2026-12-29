<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * «throttle:N,minuti» con un contatore per ogni rotta. Quello di Laravel ne tiene uno solo per visitatore (IP, o utente collegato), in comune
 * fra tutte le rotte: le segnalazioni CSP del browser consumavano i 10 tentativi di /accedi e chi entrava riceveva 429 al primo colpo.
 */
final class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request): string
    {
        $route = $request->route();

        // lo schema della rotta («/i/{slug}»), non l'indirizzo: cambiare parametro non azzera il conteggio
        return sha1(parent::resolveRequestSignature($request).'|'.implode(',', $route?->methods() ?? []).'|'.$route?->uri());
    }
}
