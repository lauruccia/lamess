<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Consultant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WelcomeConsultant extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly Consultant $consultant) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Benvenuto in Lamèss'))
            ->greeting(__('Benvenuto, :n!', ['n' => $notifiable->name]))
            ->line(__('La tua domanda di incarico è stata accettata.'))
            ->line(__('Il tuo codice attività è :c e il tuo link referral è :l.', ['c' => $this->consultant->code, 'l' => url('/r/'.$this->consultant->referral_code)]))
            ->line(__('Per completare l\'onboarding carica foto e documento d\'identità e inserisci il tuo IBAN dall\'area riservata.'))
            ->action(__('Vai alla tua area'), url('/area'));
    }
}
