<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Models\Subscription;
use App\Notifications\Concerns\OrderSummary;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderPaid extends Notification implements ShouldQueueAfterCommit
{
    use OrderSummary;
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public Order $order) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(__('Ordine :n: pagamento ricevuto', ['n' => $this->order->number]))
            ->greeting(__('Grazie per il tuo ordine!'))
            ->line(__('Abbiamo ricevuto il pagamento di :p per l\'ordine :n.', ['p' => $this->paidText(), 'n' => $this->order->number]))
            ->line(__('Stiamo preparando la tua spedizione: appena il pacco sarà affidato al corriere riceverai un\'altra email con il codice di tracciamento.'));
        $this->addOrderSummary($mail, $this->order);
        // Ordine di un abbonamento: dice quando sarà il prossimo addebito, così il cliente non ha sorprese.
        $sub = $this->order->subscription;
        if ($sub !== null && $sub->status !== Subscription::CANCELLED) {
            $done = $sub->orders()->whereIn('status', Order::PAID_STATES)->count();
            $mail->line(__('Il prossimo addebito del tuo abbonamento sarà il :d. Puoi saltare un mese, cambiare indirizzo o carta, mettere in pausa o interrompere quando vuoi dalla tua area.', ['d' => $sub->nextChargeAfter($done)->setTimezone('Europe/Rome')->format('d/m/Y')]));
        }

        return $mail->action(__('Vedi i tuoi ordini'), url('/area/ordini'));
    }

    /** Importo pagato nella valuta scelta: «1.500 KY» per KMoney (senza decimali se interi), «€ 150,00» per carta e bonifico. */
    public function paidText(): string
    {
        $o = $this->order;
        if ((float) $o->tasca_used > 0 && $o->payment_method !== 'kmoney') {
            return $o->payment_method === 'tasca'
                ? __('€ :t (pagato con i compensi della Tasca)', ['t' => Money::eur($o->total)])
                : __('€ :t (di cui € :c con i compensi della Tasca)', ['t' => Money::eur($o->total), 'c' => Money::eur($o->tasca_amount)]);
        }
        if ($o->payment_method !== 'kmoney') {
            return '€ '.Money::eur($o->total);
        }
        $ky = Money::ky($o->kmoney_amount).' KY';

        if ((float) $o->restDue() <= 0.004) {
            return $ky;
        }
        $p = ['k' => $ky, 't' => Money::eur($o->restDue())];

        return $o->kmoney_rest_method === 'transfer' ? __(':k (KMoney) più € :t con bonifico', $p) : __(':k (KMoney) più € :t con carta', $p);
    }
}
