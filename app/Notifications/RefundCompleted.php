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
        $where = match ($r->method) {
            'card' => 'sulla carta usata per pagare. A seconda della banca può servire qualche giorno lavorativo prima di vederlo nell\'estratto conto.',
            'kmoney' => 'sul tuo conto KMoney.',
            'tasca' => 'nella Tasca, come credito utilizzabile per i prossimi acquisti.',
            'transfer' => 'con bonifico bancario.',
            default => 'con lo stesso metodo usato per pagare.',
        };
        $mail = (new MailMessage)->subject("Ordine {$this->order->number}: rimborso eseguito")
            ->greeting('Il tuo rimborso è stato eseguito')
            ->line('Abbiamo rimborsato € '.Money::eur($r->amount)." per l'ordine {$this->order->number} {$where}");
        if ($r->creditNote !== null) {
            $mail->line('Documento di riferimento: nota di credito '.$r->creditNote->number.'.');
        }

        return $mail->action('Vedi il tuo ordine', $this->orderUrl());
    }
}
