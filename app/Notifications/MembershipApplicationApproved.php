<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Customers\ApplicationService;
use App\Models\MembershipApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Candidatura approvata: link personale per registrarsi. */
class MembershipApplicationApproved extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly MembershipApplication $application) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $a = $this->application;
        $mail = (new MailMessage)
            ->subject(__('La tua candidatura su Lamèss è stata approvata'))
            ->greeting(__('Ciao :n,', ['n' => $a->first_name]))
            ->line(__('abbiamo valutato il tuo profilo: sei dei nostri. Dal link qui sotto crei il tuo account Lamèss.'));
        if (filled($a->decision_note)) {
            $mail->line($a->decision_note);
        }
        $mail->action(__('Crea il tuo account'), app(ApplicationService::class)->url($a))
            ->line(__('Il link è personale e vale :g giorni: usalo solo tu.', ['g' => ApplicationService::LINK_DAYS]));
        if ($a->interest === 'consultant') {
            $mail->line(__('**Vuoi diventare incaricato alla vendita?** Prima crei il tuo account da questo link (si parte da cliente). Poi, dalla tua area personale, apri «Diventa incaricato» e invii la domanda: è quel passaggio che ti rende incaricato, con la firma della lettera d\'incarico.'));
        }

        return $mail;
    }
}
