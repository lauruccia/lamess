<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Orders\OrderNotifier;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use Illuminate\Notifications\Messages\MailMessage;

/** All'amministrazione: il cliente ha contestato un pagamento con carta presso la banca (chargeback). Ha una scadenza per rispondere. */
class OrderDisputeAdmin extends OrderMailNotification
{
    public function __construct(Order $order, public string $amount, public string $reason, public ?string $dueBy = null)
    {
        parent::__construct($order);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $mail = (new MailMessage)->subject("URGENTE: contestazione del pagamento - ordine {$o->number}")
            ->greeting('Contestazione di un pagamento con carta')
            ->line("Il cliente ha contestato con la sua banca il pagamento dell'ordine {$o->number}.")
            ->line('**Cliente:** '.($o->buyer?->name ?? '—').($o->buyer?->email ? " ({$o->buyer->email})" : ''))
            ->line("**Importo contestato:** € {$this->amount}")
            ->line("**Motivo indicato dalla banca:** {$this->reason}");
        if ($this->dueBy !== null) {
            $mail->line("**Rispondere entro il:** {$this->dueBy}");
        }
        if (($cc = OrderNotifier::mailList('lamess.orders.admin_mail_cc')) !== []) {
            $mail->cc($cc);
        }

        return $mail->line('Carica le prove (fattura, tracking, consegna) dalla dashboard di Stripe prima della scadenza, altrimenti l\'importo viene trattenuto.')
            ->action('Apri l\'ordine', OrderResource::getUrl('view', ['record' => $o]));
    }
}
