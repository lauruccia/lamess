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
        $a = ['a' => $amount];
        if ($this->event === self::PAID) {
            $mail->subject(__('Prelievo di :a pagato', $a))->line(__('Abbiamo pagato il tuo prelievo di :a: :a sono stati accreditati in KMoney e scalati dalla tua Tasca.', $a));
            if (filled($r->payment_reference)) {
                $mail->line(__('Riferimento: :r', ['r' => $r->payment_reference]));
            }
        } elseif ($this->event === self::REJECTED) {
            $mail->subject(__('Prelievo di :a respinto', $a))->line(__('La tua richiesta di prelievo di :a non è stata accettata.', $a))
                ->line(__('Motivo: :m', ['m' => $r->rejection_reason ?: '—']))->line(__('Il saldo non è stato toccato: resta tutto disponibile nella Tasca.'));
        } else {
            $mail->subject(__('Richiesta di prelievo di :a ricevuta', $a))->line(__('Abbiamo ricevuto la tua richiesta di prelievo di :a.', $a))
                ->line(__('La trovi nella Tasca con il suo stato. Ti avvisiamo quando viene pagata.'));
        }

        return $mail->action(__('Apri la Tasca'), url('/area/wallet'));
    }
}
