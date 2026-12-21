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
        $p = ['n' => $o->number, 't' => Money::eur($o->restDue())];
        $mail = (new MailMessage)->subject(__('Ordine :n: pagamento non riuscito', $p))
            ->greeting(__('Il pagamento non è andato a buon fine'))
            ->line($this->declined
                ? __('La banca ha rifiutato il pagamento con carta di € :t per l\'ordine :n.', $p)
                : __('Il pagamento con carta di € :t per l\'ordine :n non è stato completato per un errore tecnico.', $p))
            ->line(__('L\'ordine è ancora valido: puoi riprovare con la stessa carta o con un\'altra dalla pagina dell\'ordine.'));
        $this->addOrderSummary($mail, $o);

        return $mail->action(__('Riprova il pagamento'), $this->orderUrl());
    }
}
