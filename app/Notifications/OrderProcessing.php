<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: l'ordine pagato è passato in preparazione (magazzino). */
class OrderProcessing extends OrderMailNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject("Ordine {$this->order->number}: in preparazione")
            ->greeting('Stiamo preparando il tuo pacco')
            ->line("L'ordine {$this->order->number} è in preparazione nel nostro magazzino.")
            ->line('Appena lo affidiamo al corriere riceverai un\'email con il codice di tracciamento.')
            ->action('Vedi il tuo ordine', $this->orderUrl());
    }
}
