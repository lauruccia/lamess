<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\IvdLetterVersion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Richiesta di firmare la Lettera di Incarico (nuova versione o prima firma sul portale). */
class IvdLetterToSign extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly IvdLetterVersion $version, public readonly bool $reminder = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->reminder ? __('Promemoria: firma la Lettera di Incarico Lamèss') : __('Firma la Lettera di Incarico Lamèss'))
            ->greeting(__('Ciao :n,', ['n' => $notifiable->name]))
            ->line(__('devi firmare la Lettera di Incarico (versione :v) con i documenti allegati.', ['v' => $this->version->version]));
        if (filled($this->version->change_summary)) {
            $mail->line(__('**Cosa cambia:** :c', ['c' => $this->version->change_summary]));
        }

        return $mail
            ->line(__('Basta leggerla, spuntare le accettazioni e inserire il codice che ti arriva per email: ci vogliono pochi minuti.'))
            ->action(__('Leggi e firma'), url('/area/lettera'));
    }
}
