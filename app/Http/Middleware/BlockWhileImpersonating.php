<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Durante un «Accedi come» del super_admin non si fanno azioni al posto dell'utente che muovono soldi o identità:
 * pagamenti, KMoney, password, firma della lettera, IBAN e documenti, cessioni.
 *
 * Unica eccezione, «impersonation.safe:prelievo»: la richiesta di prelievo, che va comunque approvata in «Prelievi su richiesta».
 */
final class BlockWhileImpersonating
{
    public const WITHDRAWAL = 'prelievo';

    public function handle(Request $request, Closure $next, ?string $exception = null): Response
    {
        if (Impersonation::active($request) && ! ($exception === self::WITHDRAWAL && Impersonation::canRequestWithdrawal($request))) {
            $message = 'Stai guardando il portale come un altro utente: questa azione è bloccata. Può farla solo la persona dal proprio account.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            return back()->withErrors(['order' => $message, 'kmoney' => $message, 'impersonation' => $message])->with('status', null);
        }

        return $next($request);
    }
}
