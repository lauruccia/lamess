<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Payout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avviso a un INCARICATO: il bonifico dei suoi compensi è stato effettuato. */
class PayoutPaid extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly Payout $payout) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject(__('Bonifico dei compensi effettuato'))
            ->line(__('Abbiamo pagato € :a con bonifico (provvigioni fino a :p).', ['a' => $this->payout->amount, 'p' => $this->payout->period->code]))
            ->action(__('Vedi i tuoi compensi'), url('/area/statini'));
    }
}
