<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avviso a un INCARICATO sulla sua richiesta di prelievo: ricevuta («received»), pagata («paid», solo KY: per i € c'è l'avviso del bonifico) o respinta («rejected»).
 */
class WithdrawalStatusMail extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public const RECEIVED = 'received';

    public const PAID = 'paid';

    public const REJECTED = 'rejected';

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly WithdrawalRequest $request, public readonly string $event) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->request;
        $amount = WalletTransaction::format($r->gross, (string) $r->currency);
        $mail = new MailMessage;
        if ($this->event === self::PAID) {
            $mail->subject("Prelievo di {$amount} pagato")->line("Abbiamo pagato il tuo prelievo di {$amount}: {$amount} sono stati accreditati in KMoney e scalati dalla tua Tasca.");
            if (filled($r->payment_reference)) {
                $mail->line('Riferimento: '.$r->payment_reference);
            }
        } elseif ($this->event === self::REJECTED) {
            $mail->subject("Prelievo di {$amount} respinto")->line("La tua richiesta di prelievo di {$amount} non è stata accettata.")
                ->line('Motivo: '.($r->rejection_reason ?: '—'))->line('Il saldo non è stato toccato: resta tutto disponibile nella Tasca.');
        } else {
            $mail->subject("Richiesta di prelievo di {$amount} ricevuta")->line("Abbiamo ricevuto la tua richiesta di prelievo di {$amount}.")
                ->line('La trovi nella Tasca con il suo stato. Ti avvisiamo quando viene pagata.');
        }

        return $mail->action('Apri la Tasca', url('/area/wallet'));
    }
}
