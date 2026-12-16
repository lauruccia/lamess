<?php

declare(strict_types=1);

namespace App\Domain\Points;

use Locale;

/** Elenco dei paesi (codice ISO a due lettere => nome in italiano) per i Lamèss Point, ricavato dall'estensione intl. */
final class Countries
{
    /** Codici che intl conosce ma non sono paesi. */
    private const NOT_COUNTRIES = ['EU', 'EZ', 'UN', 'QO', 'XA', 'XB', 'ZZ'];

    /** @var array<string, string>|null */
    private static ?array $names = null;

    /** @return array<string, string> */
    public static function options(): array
    {
        if (self::$names !== null) {
            return self::$names;
        }
        $names = [];
        foreach (range('A', 'Z') as $a) {
            foreach (range('A', 'Z') as $b) {
                $code = $a.$b;
                $name = class_exists(Locale::class) ? Locale::getDisplayRegion('-'.$code, 'it') : $code;
                if ($name !== '' && $name !== $code && ! in_array($code, self::NOT_COUNTRIES, true)) {
                    $names[$code] = $name;
                }
            }
        }
        if (! isset($names['IT'])) {
            $names['IT'] = 'Italia';
        }
        asort($names, SORT_LOCALE_STRING);

        return self::$names = $names;
    }

    public static function name(?string $code): string
    {
        $code = strtoupper((string) $code);

        return self::options()[$code] ?? $code;
    }
}
