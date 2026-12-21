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
            $mail = (new MailMessage)->subject(__('Ordine :n: reso approvato', ['n' => $n]))
                ->greeting(__('Il tuo reso è stato approvato'))
                ->line(__('Abbiamo accettato la richiesta di reso per l\'ordine :n.', ['n' => $n]));
            if ($rq->creditNote !== null) {
                $mail->line(__('Abbiamo emesso la nota di credito :c di € :t.', ['c' => $rq->creditNote->number, 't' => Money::eur($rq->creditNote->total)]));
            }
            $mail->line(__('Quando il rimborso sarà eseguito riceverai un\'altra email.'));
        } else {
            $mail = (new MailMessage)->subject(__('Ordine :n: richiesta di reso non accolta', ['n' => $n]))
                ->greeting(__('La richiesta di reso non è stata accolta'))
                ->line(__('Non abbiamo potuto accettare la richiesta di reso per l\'ordine :n.', ['n' => $n]));
        }
        if (filled($rq->admin_note)) {
            $mail->line(__('**Messaggio:** :m', ['m' => $rq->admin_note]));
        }

        return $mail->line(__('Per dubbi rispondi a questa email o apri un ticket dalla tua area.'))
            ->action(__('Vedi il tuo ordine'), $this->orderUrl());
    }
}
