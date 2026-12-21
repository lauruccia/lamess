<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ReturnRequest;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: esito della richiesta di reso (approvata con nota di credito, oppure rifiutata con il motivo). */
class ReturnRequestDecided extends OrderMailNotification
{
    public function __construct(public ReturnRequest $request)
    {
        parent::__construct($request->order);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $rq = $this->request;
        $n = $this->order->number;
        if ($rq->status === ReturnRequest::APPROVED) {
            $mail = (new MailMessage)->subject("Ordine {$n}: reso approvato")
                ->greeting('Il tuo reso è stato approvato')
                ->line("Abbiamo accettato la richiesta di reso per l'ordine {$n}.");
            if ($rq->creditNote !== null) {
                $mail->line('Abbiamo emesso la nota di credito '.$rq->creditNote->number.' di € '.Money::eur($rq->creditNote->total).'.');
            }
            $mail->line('Quando il rimborso sarà eseguito riceverai un\'altra email.');
        } else {
            $mail = (new MailMessage)->subject("Ordine {$n}: richiesta di reso non accolta")
                ->greeting('La richiesta di reso non è stata accolta')
                ->line("Non abbiamo potuto accettare la richiesta di reso per l'ordine {$n}.");
        }
        if (filled($rq->admin_note)) {
            $mail->line('**Messaggio:** '.$rq->admin_note);
        }

        return $mail->line('Per dubbi rispondi a questa email o apri un ticket dalla tua area.')
            ->action('Vedi il tuo ordine', $this->orderUrl());
    }
}
