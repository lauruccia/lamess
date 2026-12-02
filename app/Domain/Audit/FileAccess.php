<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Models\Consultant;
use Illuminate\Database\Eloquent\Model;

/**
 * Traccia chi apre i file riservati del back-office (documenti d'identità, contratti, lettere firmate, fatture, estratti, ricevute).
 * Nel registro finiscono solo il tipo di file, il suo numero e il codice dell'incaricato: mai il contenuto né dati personali.
 */
final class FileAccess
{
    public static function record(string $kind, Model $file, ?Consultant $consultant = null): void
    {
        $who = $consultant?->code;
        AuditLog::record(
            'file.accessed',
            "Aperto {$kind} n. {$file->getKey()}".($who !== null && $who !== '' ? " dell'incaricato {$who}" : ''),
            $file,
            ['tipo' => $kind],
        );
    }
}
