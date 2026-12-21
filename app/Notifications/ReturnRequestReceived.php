<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ReturnRequest;
use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: conferma che la sua richiesta di reso è arrivata e verrà valutata. */
class ReturnRequestReceived extends OrderMailNotification
{
    public function __construct(public ReturnRequest $request)
    {
        parent::__construct($request->order);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("Ordine {$this->order->number}: richiesta di reso ricevuta")
            ->greeting('Abbiamo ricevuto la tua richiesta di reso')
            ->line("Per l'ordine {$this->order->number} hai chiesto il reso di:");
        foreach (ReturnRequestAdmin::itemLines($this->request) as $line) {
            $mail->line($line);
        }

        return $mail->line('La valutiamo al più presto e ti scriviamo l\'esito. Puoi seguirla anche dalla pagina dell\'ordine.')
            ->action('Vedi il tuo ordine', $this->orderUrl());
    }
}
