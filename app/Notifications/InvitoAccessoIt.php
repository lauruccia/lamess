<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/** Invito all'incaricato creato dall'admin: il link porta alla pagina pubblica /password-reset/{token} per scegliere la password. */
final class InvitoAccessoIt extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject(__('Lamèss — il tuo accesso al portale'))
            ->greeting(__('Benvenuto in Lamèss!'))
            ->line(__('È stato creato il tuo accesso al portale degli incaricati. Per entrare scegli la tua password.'))
            ->action(__('Scegli la password'), $this->resetUrl($notifiable))
            ->line(__('Il link vale :m minuti. Se è scaduto, vai su «Password dimenticata» nella pagina di accesso e ne ricevi uno nuovo.', ['m' => $minutes]))
            ->salutation('Lamèss');
    }
}
