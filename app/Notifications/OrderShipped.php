<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderShipped extends Notification implements ShouldQueueAfterCommit
{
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
        $n = ['n' => $this->order->number, 'c' => (string) $this->order->carrier];
        $mail = (new MailMessage)->subject(__('Ordine :n: spedito', $n))
            ->greeting(__('Il tuo ordine è in viaggio!'))
            ->line($this->order->carrier
                ? __('L\'ordine :n è stato affidato al corriere :c e arriverà all\'indirizzo di spedizione indicato.', $n)
                : __('L\'ordine :n è stato affidato al corriere e arriverà all\'indirizzo di spedizione indicato.', $n));
        if (filled($this->order->tracking_code)) {
            $mail->line(__('Codice di tracciamento: **:t**', ['t' => $this->order->tracking_code]));
        }

        return $mail->action(__('Vedi il tuo ordine'), url("/area/ordini/{$this->order->id}"));
    }
}
