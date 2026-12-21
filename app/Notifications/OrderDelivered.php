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
        $mail = (new MailMessage)->subject("Ordine {$this->order->number}: consegnato")
            ->greeting('Il tuo ordine è arrivato')
            ->line("L'ordine {$this->order->number} risulta consegnato. Speriamo che i prodotti ti piacciano!");
        $deadline = ReturnRequestService::deadline($this->order);
        if ($deadline !== null) {
            $mail->line('Se qualcosa non va puoi chiedere un reso dalla pagina dell\'ordine entro il '.$deadline->setTimezone(new \DateTimeZone('Europe/Rome'))->format('d/m/Y').'.');
        }

        return $mail->line('Se non hai ricevuto il pacco rispondi a questa email o apri un ticket dalla tua area.')
            ->action('Vedi il tuo ordine', $this->orderUrl());
    }
}
