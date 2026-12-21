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
        $mail = (new MailMessage)->subject("Ordine {$o->number}: annullato")
            ->greeting('Il tuo ordine è stato annullato')
            ->line("L'ordine {$o->number} di € ".Money::eur($o->total).' è stato annullato perché il pagamento non è stato completato. Non ti è stato addebitato nulla.');
        if ($o->payments()->where('method', 'kmoney')->where('status', 'refunded')->exists()) {
            $mail->line('La quota pagata in KMoney ('.Money::ky($o->kmoney_amount).' KY) è stata riaccreditata sul tuo conto KMoney.');
        }
        if ((float) $o->tasca_used > 0) {
            $mail->line('I compensi della Tasca usati per questo ordine (€ '.Money::eur($o->tasca_used).') sono tornati disponibili.');
        }

        return $mail->line('Se vuoi ancora i prodotti puoi fare un nuovo ordine dal negozio. Per dubbi rispondi a questa email.')
            ->action('Vai al negozio', url('/negozio'));
    }
}
