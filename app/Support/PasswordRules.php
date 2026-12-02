<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/** Regola unica per le nuove password: lunghezza minima, più il controllo sulle password già comparse in violazioni di dati. */
final class PasswordRules
{
    public static function min(int $length): Password
    {
        $rule = Password::min($length);

        // Il controllo interroga un servizio esterno; se non risponde la password passa (il controllo non blocca mai un cambio password).
        return config('lamess.password_leak_check') ? $rule->uncompromised() : $rule;
    }
}
