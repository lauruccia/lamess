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
        $who = $o->buyer?->name ?? __('Un cliente');
        $mail = (new MailMessage)->subject(__('Nuovo ordine di un tuo cliente: :c', ['c' => $o->buyer?->name ?? $o->number]))
            ->greeting(__('Un tuo cliente ha fatto un ordine'))
            ->line(__(':c ha completato l\'ordine :n di € :t.', ['c' => $who, 'n' => $o->number, 't' => Money::eur($o->total)]));
        foreach ($o->items->whereNull('parent_item_id') as $it) {
            $mail->line("• {$it->qty} × {$it->name}");
        }
        if ($o->subscription_id !== null) {
            $mail->line(__('È un addebito del suo abbonamento.'));
        }

        return $mail->line(__('Puoi seguire i tuoi clienti e i loro ordini dalla tua area.'))
            ->action(__('Vai alla tua area'), url('/area'));
    }
}
