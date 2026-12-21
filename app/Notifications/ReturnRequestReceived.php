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
        $n = ['n' => $this->order->number];
        $mail = (new MailMessage)->subject(__('Ordine :n: richiesta di reso ricevuta', $n))
            ->greeting(__('Abbiamo ricevuto la tua richiesta di reso'))
            ->line(__('Per l\'ordine :n hai chiesto il reso di:', $n));
        foreach (ReturnRequestAdmin::itemLines($this->request) as $line) {
            $mail->line($line);
        }

        return $mail->line(__('La valutiamo al più presto e ti scriviamo l\'esito. Puoi seguirla anche dalla pagina dell\'ordine.'))
            ->action(__('Vedi il tuo ordine'), $this->orderUrl());
    }
}
