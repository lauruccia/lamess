<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/** All'incaricato: un suo cliente ha completato (pagato) un ordine. Niente indirizzi né dati di pagamento del cliente. */
class ClientOrderForConsultant extends OrderMailNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $mail = (new MailMessage)->subject('Nuovo ordine di un tuo cliente: '.($o->buyer?->name ?? $o->number))
            ->greeting('Un tuo cliente ha fatto un ordine')
            ->line(($o->buyer?->name ?? 'Un cliente').' ha completato l\'ordine '.$o->number.' di € '.Money::eur($o->total).'.');
        foreach ($o->items->whereNull('parent_item_id') as $it) {
            $mail->line("• {$it->qty} × {$it->name}");
        }
        if ($o->subscription_id !== null) {
            $mail->line('È un addebito del suo abbonamento.');
        }

        return $mail->line('Puoi seguire i tuoi clienti e i loro ordini dalla tua area.')
            ->action('Vai alla tua area', url('/area'));
    }
}
