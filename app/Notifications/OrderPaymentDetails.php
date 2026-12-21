<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Concerns\OrderSummary;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Dati per completare il pagamento di un ordine ancora in attesa: IBAN e causale per il bonifico,
 * oppure il link all'ordine per pagare con carta / confermare KMoney. Parte quando l'ordine con bonifico è registrato
 * e ogni volta che l'admin preme «Invia di nuovo i dati di pagamento».
 */
class OrderPaymentDetails extends Notification implements ShouldQueueAfterCommit
{
    use OrderSummary;
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public Order $order, public bool $reminder = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $url = url("/area/ordini/{$o->id}");
        $n = ['n' => $o->number];
        $mail = (new MailMessage)->subject($this->reminder ? __('Promemoria · Ordine :n: come completare il pagamento', $n) : __('Nuovo ordine :n e richiesta di pagamento', $n))
            ->greeting($this->reminder ? __('Il tuo ordine è ancora in attesa di pagamento') : __('Abbiamo registrato il tuo ordine'))
            ->line(__('Ordine :n: l\'ordine sarà confermato e preparato appena riceviamo il pagamento.', $n));

        $kmoneyDue = $o->payment_method === 'kmoney' && ! $o->payments()->where('method', 'kmoney')->where('status', 'paid')->exists();
        $rest = $o->restDue();
        $restMethod = $o->payment_method === 'kmoney' ? $o->kmoney_rest_method : $o->payment_method;
        $action = __('Vedi il tuo ordine');

        if ($kmoneyDue) {
            $mail->line(__('**Passo 1 · KMoney.** Conferma il pagamento di :k KY dalla pagina dell\'ordine.', ['k' => Money::ky($o->kmoney_amount)]));
            $action = __('Conferma il pagamento');
        }
        if ($o->payment_method === 'kmoney' && $restMethod === null && (float) $rest > 0.004) {
            $mail->line(__('Restano € :t: dalla pagina dell\'ordine scegli se pagarli con carta o con bonifico.', ['t' => Money::eur($rest)]));
        } elseif ($restMethod === 'transfer') {
            $mail->line(($kmoneyDue ? __('**Passo 2 · Bonifico.**') : __('**Bonifico.**')).' '.__('Fai un bonifico con questi dati:'))
                ->line((string) config('lamess.bank_transfer_instructions'))
                ->line(__('**Importo:** € :t', ['t' => Money::eur($rest)]))
                ->line(__('**Causale:** :n', $n));
        } elseif ($restMethod === 'card') {
            $mail->line(($kmoneyDue ? __('**Passo 2 · Carta.**') : __('**Carta.**')).' '.__('Paga € :t con carta di credito o debito dalla pagina dell\'ordine: ci vuole un minuto.', ['t' => Money::eur($rest)]));
            $action = $kmoneyDue ? $action : __('Paga con carta');
        }

        $this->addOrderSummary($mail, $o);

        return $mail->line(__('Per qualsiasi dubbio rispondi a questa email o apri un ticket dalla tua area.'))->action($action, $url);
    }
}
