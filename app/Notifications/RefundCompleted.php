<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Refund;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: un rimborso è stato eseguito (carta, KMoney, bonifico o Tasca). */
class RefundCompleted extends OrderMailNotification
{
    public function __construct(public Refund $refund)
    {
        parent::__construct($refund->order);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->refund;
        $p = ['n' => $this->order->number, 't' => Money::eur($r->amount)];
        $where = match ($r->method) {
            'card' => __('Abbiamo rimborsato € :t per l\'ordine :n sulla carta usata per pagare. A seconda della banca può servire qualche giorno lavorativo prima di vederlo nell\'estratto conto.', $p),
            'kmoney' => __('Abbiamo rimborsato € :t per l\'ordine :n sul tuo conto KMoney.', $p),
            'tasca' => __('Abbiamo rimborsato € :t per l\'ordine :n nella Tasca, come credito utilizzabile per i prossimi acquisti.', $p),
            'transfer' => __('Abbiamo rimborsato € :t per l\'ordine :n con bonifico bancario.', $p),
            default => __('Abbiamo rimborsato € :t per l\'ordine :n con lo stesso metodo usato per pagare.', $p),
        };
        $mail = (new MailMessage)->subject(__('Ordine :n: rimborso eseguito', $p))
            ->greeting(__('Il tuo rimborso è stato eseguito'))
            ->line($where);
        if ($r->creditNote !== null) {
            $mail->line(__('Documento di riferimento: nota di credito :c.', ['c' => $r->creditNote->number]));
        }

        return $mail->action(__('Vedi il tuo ordine'), $this->orderUrl());
    }
}
