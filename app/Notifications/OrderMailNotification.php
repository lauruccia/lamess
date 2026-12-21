<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Concerns\OrderSummary;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/** Base delle email sulla vita di un ordine: in coda dopo il commit, tre tentativi. */
abstract class OrderMailNotification extends Notification implements ShouldQueueAfterCommit
{
    use OrderSummary;
    use Queueable;

    public int $tries = 3;

    public function __construct(public Order $order) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    protected function orderUrl(): string
    {
        return url("/area/ordini/{$this->order->id}");
    }
}
