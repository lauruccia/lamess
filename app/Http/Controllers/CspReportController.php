<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Segnalazioni CSP dei browser: una riga di log al giorno per ogni combinazione regola + origine bloccata, senza dati del visitatore. */
class CspReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $report = json_decode(substr($request->getContent(), 0, 10_000), true)['csp-report'] ?? null;
        if (is_array($report)) {
            $rule = self::clean($report['effective-directive'] ?? $report['violated-directive'] ?? '');
            $blocked = (string) (is_string($report['blocked-uri'] ?? null) ? $report['blocked-uri'] : '');
            $origin = self::clean(parse_url($blocked, PHP_URL_HOST) ?: $blocked);
            // le estensioni del browser non riguardano il sito
            if ($rule !== '' && preg_match('/extension/i', $blocked) !== 1 && Cache::add('lamess.csp.'.hash('xxh128', $rule.'|'.$origin), 1, 86400)) {
                $page = is_string($report['document-uri'] ?? null) ? (string) parse_url($report['document-uri'], PHP_URL_PATH) : '';
                Log::warning('CSP: risorsa fuori dalle regole (solo segnalazione)', ['regola' => $rule, 'origine' => $origin, 'pagina' => self::clean($page)]);
            }
        }

        return response()->noContent();
    }

    private static function clean(mixed $value): string
    {
        return is_string($value) ? substr((string) preg_replace('/[^\w.:\/-]/', '', $value), 0, 120) : '';
    }
}
