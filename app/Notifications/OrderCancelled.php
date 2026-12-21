<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/** Al cliente: l'ordine non pagato è stato annullato (dall'amministrazione o per bonifico mai arrivato). */
class OrderCancelled extends OrderMailNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $mail = (new MailMessage)->subject(__('Ordine :n: annullato', ['n' => $o->number]))
            ->greeting(__('Il tuo ordine è stato annullato'))
            ->line(__('L\'ordine :n di € :t è stato annullato perché il pagamento non è stato completato. Non ti è stato addebitato nulla.', ['n' => $o->number, 't' => Money::eur($o->total)]));
        if ($o->payments()->where('method', 'kmoney')->where('status', 'refunded')->exists()) {
            $mail->line(__('La quota pagata in KMoney (:k KY) è stata riaccreditata sul tuo conto KMoney.', ['k' => Money::ky($o->kmoney_amount)]));
        }
        if ((float) $o->tasca_used > 0) {
            $mail->line(__('I compensi della Tasca usati per questo ordine (€ :t) sono tornati disponibili.', ['t' => Money::eur($o->tasca_used)]));
        }

        return $mail->line(__('Se vuoi ancora i prodotti puoi fare un nuovo ordine dal negozio. Per dubbi rispondi a questa email.'))
            ->action(__('Vai al negozio'), url('/negozio'));
    }
}
