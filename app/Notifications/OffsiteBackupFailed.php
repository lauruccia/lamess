<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avviso alla titolare: la copia del backup fuori dal server non è partita. */
class OffsiteBackupFailed extends Notification
{
    public function __construct(public readonly string $kind, public readonly string $error) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->error()->subject('Backup: copia esterna non riuscita')
            ->greeting('La copia esterna del backup non è partita')
            ->line('Che cosa: '.$this->kind.'.')
            ->line('Motivo: '.$this->error)
            ->line('Le copie sul server non dipendono da questo invio. Il portale riprova da solo al prossimo giro.')
            ->action('Apri la pagina Backup', url('/admin/backup'));
    }
}
