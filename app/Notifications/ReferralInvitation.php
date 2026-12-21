<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Customers\ReferralInviteService;
use App\Models\ReferralInvite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email di invito inviata dal portale a nome di un incaricato, con il link personale dell'invito. */
class ReferralInvitation extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly ReferralInvite $invite, public readonly bool $reminder = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $from = $this->invite->consultant->name;
        $name = trim((string) $this->invite->recipient_name);

        return (new MailMessage)
            ->subject($this->reminder ? __('Promemoria: l\'invito di :f su Lamèss', ['f' => $from]) : __(':f ti invita su Lamèss', ['f' => $from]))
            ->greeting($name !== '' ? __('Ciao :n,', ['n' => $name]) : __('Ciao,'))
            ->line(__(':f ti ha invitato a registrarti su Lamèss.', ['f' => $from]))
            ->line(__('La registrazione è gratuita: dal link qui sotto crei il tuo account e potrai ordinare i prodotti dal negozio.'))
            ->action(__('Registrati su Lamèss'), app(ReferralInviteService::class)->url($this->invite))
            ->line(__('Se non conosci questa persona o non ti interessa, puoi ignorare questa email: non succede nulla.'));
    }
}
