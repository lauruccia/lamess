<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Avvio del portale (`lamess.tasca_started_on`, ora italiana). I compensi precedenti vengono da un altro sistema:
 * l'amministrazione li vede, l'incaricato no.
 */
final class PortalStart
{
    /** In UTC, come le date salvate. */
    public static function at(): CarbonImmutable
    {
        return self::rome()->utc();
    }

    /** Primo mese mostrato all'incaricato (formato dei periodi, «2026-10»): quello in cui parte il portale. */
    public static function month(): string
    {
        return self::rome()->format('Y-m');
    }

    /** Prima settimana ISO mostrata all'incaricato («2026-W42»). */
    public static function week(): string
    {
        return self::rome()->format('o-\WW');
    }

    private static function rome(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) config('lamess.tasca_started_on', '2026-10-16'), 'Europe/Rome');
    }
}
