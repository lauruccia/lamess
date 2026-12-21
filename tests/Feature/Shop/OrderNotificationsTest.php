<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Domain\Orders\OrderService;
use App\Domain\Orders\PaymentProvider;
use App\Domain\Orders\PaymentResult;
use App\Domain\Orders\RefundService;
use App\Domain\Orders\ReturnRequestService;
use App\Domain\Orders\ReturnService;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Notifications\ClientOrderForConsultant;
use App\Notifications\OrderCancelled;
use App\Notifications\OrderDelivered;
use App\Notifications\OrderPaid;
use App\Notifications\OrderPaymentFailed;
use App\Notifications\OrderProcessing;
use App\Notifications\RefundCompleted;
use App\Notifications\ReturnRequestAdmin;
use App\Notifications\ReturnRequestDecided;
use App\Notifications\ReturnRequestReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** Email sulla vita dell'ordine: cliente, amministrazione e incaricato, ognuna con il suo interruttore. */
final class OrderNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use ShopDb;

    private function order(string $method = 'card', bool $pay = true): Order
    {
        Notification::fake();
        $this->plan();
        $p = $this->product('A', '100.00');
        $orders = app(OrderService::class);
        $order = $orders->place($this->buyer($this->activeSponsor()), [$p->id => 2], 'IT', $method, $this->billing());
        if ($pay) {
            $orders->markPaid($order);
        }

        return $order->fresh();
    }

    public function test_customer_is_told_about_each_fulfilment_step_and_the_paid_mail_has_the_summary(): void
    {
        $order = $this->order('transfer');
        $svc = app(OrderService::class);

        Notification::assertSentTo($order->buyer, OrderPaid::class, function (OrderPaid $n) use ($order): bool {
            $text = implode("\n", $n->toMail($order->buyer)->introLines);

            return str_contains($text, 'Prodotto A') && str_contains($text, 'Via Roma 1') && str_contains($text, 'Totale');
        });
        $svc->startProcessing($order);
        Notification::assertSentTo($order->buyer, OrderProcessing::class);
        $svc->ship($order->fresh(), 'TRK1', 'BRT');
        $svc->markDelivered($order->fresh());
        Notification::assertSentTo($order->buyer, OrderDelivered::class);
    }

    public function test_switched_off_notice_is_not_sent(): void
    {
        config(['lamess.orders.notify.processing' => false]);
        $order = $this->order('transfer');

        app(OrderService::class)->startProcessing($order);

        Notification::assertNotSentTo($order->buyer, OrderProcessing::class);
    }

    public function test_cancelled_unpaid_order_notifies_the_customer(): void
    {
        $order = $this->order('transfer', pay: false);

        app(OrderService::class)->cancel($order);

        Notification::assertSentTo($order->buyer, OrderCancelled::class);
    }

    public function test_declined_card_on_a_single_order_sends_the_customer_a_retry_link(): void
    {
        $this->app->instance(PaymentProvider::class, new class implements PaymentProvider
        {
            public function name(): string
            {
                return 'test';
            }

            public function charge(Order $order, array $details = []): PaymentResult
            {
                return new PaymentResult(false, null, 'card_declined');
            }
        });
        $order = $this->order('card', pay: false);

        $this->assertFalse(app(OrderService::class)->payByCard($order));

        Notification::assertSentTo($order->buyer, OrderPaymentFailed::class, fn (OrderPaymentFailed $n): bool => $n->declined
            && $n->toMail($order->buyer)->actionUrl === url("/area/ordini/{$order->id}"));
    }

    public function test_return_request_notifies_admin_and_customer_and_the_decision_reaches_the_customer(): void
    {
        config(['lamess.mail_enabled' => true, 'lamess.orders.admin_mail_to' => 'ordini@example.test']);
        $order = $this->order('transfer');
        $svc = app(OrderService::class);
        $svc->ship($order, 'TRK1', 'BRT');
        $order = $svc->markDelivered($order->fresh());
        $requests = app(ReturnRequestService::class);

        $rq = $requests->request($order, $order->buyer, [$order->items->first()->id => 1], 'Confezione rovinata');
        Notification::assertSentOnDemand(ReturnRequestAdmin::class, fn (ReturnRequestAdmin $n, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === ['ordini@example.test']);
        Notification::assertSentTo($order->buyer, ReturnRequestReceived::class);

        $note = app(ReturnService::class)->refund($order->fresh(), [$order->items->first()->id => 1], 'Confezione rovinata');
        $requests->approve($rq, $note, 'Ci scusiamo per il disagio');
        $this->assertSame(ReturnRequest::APPROVED, $rq->refresh()->status);
        Notification::assertSentTo($order->buyer, ReturnRequestDecided::class, function (ReturnRequestDecided $n) use ($order, $note): bool {
            $text = implode("\n", $n->toMail($order->buyer)->introLines);

            return str_contains($text, $note->number) && str_contains($text, 'Ci scusiamo');
        });
    }

    public function test_refund_marked_done_by_hand_notifies_the_customer(): void
    {
        $order = $this->order('transfer');
        $note = app(ReturnService::class)->refund($order, [$order->items->first()->id => 1], 'reso');
        [$refund] = app(RefundService::class)->payBack($order->fresh(), $note);
        Notification::assertNotSentTo($order->buyer, RefundCompleted::class);

        app(RefundService::class)->markDone($refund, 'CRO123');

        Notification::assertSentTo($order->buyer, RefundCompleted::class);
    }

    public function test_consultant_is_told_when_a_client_pays_but_not_for_own_purchases(): void
    {
        $order = $this->order('transfer', pay: false);
        $consultantUser = User::factory()->create(['email' => 'incaricato@example.test']);
        $order->beneficiary->update(['user_id' => $consultantUser->id]);

        app(OrderService::class)->markPaid($order);

        Notification::assertSentTo($consultantUser, ClientOrderForConsultant::class);
    }

    public function test_shipped_orders_become_delivered_after_the_set_days(): void
    {
        config(['lamess.orders.auto_deliver_days' => 7]);
        $order = $this->order('transfer');
        $svc = app(OrderService::class);
        $svc->ship($order, 'TRK1', 'BRT');
        $order->refresh()->update(['shipped_at' => now()->subDays(8)]);

        $this->artisan('lamess:consegne')->assertSuccessful();

        $this->assertSame('delivered', $order->refresh()->status);
        Notification::assertSentTo($order->buyer, OrderDelivered::class);
        $this->assertStringContainsString('in automatico', (string) $order->events()->where('type', 'delivered')->value('message'));
    }

    public function test_recently_shipped_orders_are_left_alone(): void
    {
        config(['lamess.orders.auto_deliver_days' => 7]);
        $order = $this->order('transfer');
        app(OrderService::class)->ship($order, 'TRK1', 'BRT');

        $this->artisan('lamess:consegne')->assertSuccessful();

        $this->assertSame('shipped', $order->refresh()->status);
    }
}
