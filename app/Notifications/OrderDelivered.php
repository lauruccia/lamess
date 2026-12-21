<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Orders\ReturnRequestService;
use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: l'ordine risulta consegnato; ricorda entro quando si può chiedere un reso. */
class OrderDelivered extends OrderMailNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $n = ['n' => $this->order->number];
        $mail = (new MailMessage)->subject(__('Ordine :n: consegnato', $n))
            ->greeting(__('Il tuo ordine è arrivato'))
            ->line(__('L\'ordine :n risulta consegnato. Speriamo che i prodotti ti piacciano!', $n));
        $deadline = ReturnRequestService::deadline($this->order);
        if ($deadline !== null) {
            $mail->line(__('Se qualcosa non va puoi chiedere un reso dalla pagina dell\'ordine entro il :d.', ['d' => $deadline->setTimezone(new \DateTimeZone('Europe/Rome'))->format('d/m/Y')]));
        }

        return $mail->line(__('Se non hai ricevuto il pacco rispondi a questa email o apri un ticket dalla tua area.'))
            ->action(__('Vedi il tuo ordine'), $this->orderUrl());
    }
}
