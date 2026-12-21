<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: l'ordine pagato è passato in preparazione (magazzino). */
class OrderProcessing extends OrderMailNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $n = ['n' => $this->order->number];

        return (new MailMessage)->subject(__('Ordine :n: in preparazione', $n))
            ->greeting(__('Stiamo preparando il tuo pacco'))
            ->line(__('L\'ordine :n è in preparazione nel nostro magazzino.', $n))
            ->line(__('Appena lo affidiamo al corriere riceverai un\'email con il codice di tracciamento.'))
            ->action(__('Vedi il tuo ordine'), $this->orderUrl());
    }
}
