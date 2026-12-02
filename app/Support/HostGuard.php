<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Difende i link generati dal portale (reset password, inviti, redirect) da un'intestazione Host falsificata.
 *
 * Se la richiesta arriva con un Host che non è quello del sito (APP_URL, con o senza «www.», più gli eventuali
 * LAMESS_EXTRA_HOSTS), ogni indirizzo che il portale costruisce usa APP_URL al posto dell'Host ricevuto.
 * Con l'Host giusto non cambia nulla: nessun rischio di spezzare accessi o cookie su www / senza www.
 */
final class HostGuard
{
    /** @param  list<string>  $extraHosts */
    public static function apply(Request $request, string $appUrl, array $extraHosts = []): bool
    {
        $parts = parse_url($appUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        $https = strtolower((string) ($parts['scheme'] ?? '')) === 'https';
        if ($https) {
            URL::forceScheme('https');
        }
        if (in_array(strtolower($request->getHost()), self::allowed($host, $extraHosts), true)) {
            return false;
        }
        URL::forceRootUrl(rtrim($appUrl, '/'));

        return true;
    }

    /**
     * @param  list<string>  $extraHosts
     * @return list<string>
     */
    public static function allowed(string $host, array $extraHosts = []): array
    {
        $all = [];
        foreach ([$host, ...$extraHosts] as $h) {
            $h = strtolower(trim($h));
            if ($h === '') {
                continue;
            }
            $bare = str_starts_with($h, 'www.') ? substr($h, 4) : $h;
            foreach ([$bare, 'www.'.$bare] as $v) {
                $all[] = $v;
                if (function_exists('idn_to_ascii') && ($ascii = idn_to_ascii($v)) !== false) {
                    $all[] = $ascii;
                }
                if (function_exists('idn_to_utf8') && ($utf = idn_to_utf8($v)) !== false) {
                    $all[] = $utf;
                }
            }
        }

        return array_values(array_unique($all));
    }
}
