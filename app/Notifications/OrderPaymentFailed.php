<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: il pagamento con carta di un ordine singolo non è riuscito; il link riporta all'ordine per riprovare. */
class OrderPaymentFailed extends OrderMailNotification
{
    public function __construct(Order $order, public bool $declined = true)
    {
        parent::__construct($order);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $mail = (new MailMessage)->subject("Ordine {$o->number}: pagamento non riuscito")
            ->greeting('Il pagamento non è andato a buon fine')
            ->line($this->declined
                ? 'La banca ha rifiutato il pagamento con carta di € '.Money::eur($o->restDue())." per l'ordine {$o->number}."
                : 'Il pagamento con carta di € '.Money::eur($o->restDue())." per l'ordine {$o->number} non è stato completato per un errore tecnico.")
            ->line('L\'ordine è ancora valido: puoi riprovare con la stessa carta o con un\'altra dalla pagina dell\'ordine.');
        $this->addOrderSummary($mail, $o);

        return $mail->action('Riprova il pagamento', $this->orderUrl());
    }
}
