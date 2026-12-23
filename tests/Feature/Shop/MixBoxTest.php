<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Domain\Billing\InvoiceService;
use App\Domain\Orders\OrderException;
use App\Domain\Orders\OrderService;
use App\Domain\Orders\PaymentProvider;
use App\Domain\Orders\PaymentResult;
use App\Domain\Subscriptions\SubscriptionService;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** Box componibile: il cliente sceglie quante scatole di ogni gusto mettere nella box, fino al totale fissato dall'amministratore. */
final class MixBoxTest extends TestCase
{
    use RefreshDatabase;
    use ShopDb;

    private Product $box;

    private Product $camomilla;

    private Product $detox;

    private Product $ginseng;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->plan();
        $this->shipping('10.00');
        $this->openPeriod(now('Europe/Rome')->format('Y-m'));
        $this->app->instance(PaymentProvider::class, new class implements PaymentProvider
        {
            public function name(): string
            {
                return 'test';
            }

            public function charge(Order $order, array $details = []): PaymentResult
            {
                return new PaymentResult(true, 'T-'.$order->id);
            }
        });
        // I gusti sono prodotti «scatola» non pubblicati: servono per il nome e la giacenza.
        $this->camomilla = $this->product('S20-CAM', '0', ['name' => 'Camomilla Luce di Stelle', 'active' => false, 'stock_qty' => 50]);
        $this->detox = $this->product('S20-DET', '0', ['name' => 'Tisana Detox', 'active' => false]);
        $this->ginseng = $this->product('S20-GIN', '0', ['name' => 'Ginseng Amaro', 'active' => false]);
        $this->box = $this->product('200-BOXMISTA', '98.36065574', ['name' => '200pz Box Tisane misto', 'mix_boxes' => 10, 'mix_box_pieces' => 20,
            'mix_choices' => [$this->camomilla->id, $this->detox->id, $this->ginseng->id]]);
    }

    public function test_the_order_keeps_the_chosen_composition_and_stock_goes_down_per_flavour(): void
    {
        $u = $this->buyer($this->activeSponsor());
        $o = app(OrderService::class)->place($u, [$this->box->id => 1], 'IT', 'card', $this->billing(), mixes: ['me:'.$this->box->id => [$this->camomilla->id => 6, $this->detox->id => 4]]);

        $item = $o->items->firstWhere('product_id', $this->box->id);
        $this->assertSame('6 × Camomilla Luce di Stelle, 4 × Tisana Detox', $item->mixSummary());
        $this->assertSame(44, $this->camomilla->fresh()->stock_qty);

        app(OrderService::class)->cancel($o);
        $this->assertSame(50, $this->camomilla->fresh()->stock_qty);
    }

    public function test_the_composition_must_fill_the_box_exactly_with_allowed_flavours(): void
    {
        $u = $this->buyer($this->activeSponsor());
        foreach ([[], [$this->camomilla->id => 9], [$this->camomilla->id => 11], [$this->camomilla->id => 5, 999 => 5]] as $mix) {
            try {
                app(OrderService::class)->place($u, [$this->box->id => 1], 'IT', 'card', $this->billing(), mixes: ['me:'.$this->box->id => $mix]);
                $this->fail('Composizione non valida accettata: '.json_encode($mix));
            } catch (OrderException) {
                $this->assertTrue(true);
            }
        }
        // Due box = 20 scatole.
        $o = app(OrderService::class)->place($u, [$this->box->id => 2], 'IT', 'card', $this->billing(), mixes: ['me:'.$this->box->id => [$this->camomilla->id => 10, $this->ginseng->id => 10]]);
        $this->assertSame(2, $o->items->firstWhere('product_id', $this->box->id)->qty);
    }

    public function test_the_invoice_line_carries_the_composition(): void
    {
        $u = $this->buyer($this->activeSponsor());
        $o = app(OrderService::class)->place($u, [$this->box->id => 1], 'IT', 'card', $this->billing(), mixes: ['me:'.$this->box->id => [$this->ginseng->id => 10]]);
        $o = app(OrderService::class)->markPaid($o, 'T-1');
        $inv = $o->fresh()->invoice ?? app(InvoiceService::class)->issueForOrder($o->fresh());

        $this->assertStringContainsString('Composizione: 10 × Ginseng Amaro', $inv->lines->first()->description);
    }

    public function test_cart_accepts_a_full_box_and_merges_two_compositions(): void
    {
        $u = $this->buyer($this->activeSponsor());
        $this->actingAs($u);

        $this->post('/carrello/aggiungi', ['product_id' => $this->box->id, 'qty' => 1, 'mix' => [$this->camomilla->id => 3]])->assertSessionHasErrors('order');
        $this->assertSame([], (array) session('cart', []));

        $this->post('/carrello/aggiungi', ['product_id' => $this->box->id, 'qty' => 1, 'mix' => [$this->camomilla->id => 3, $this->detox->id => 7]])->assertRedirect('/carrello');
        $this->post('/carrello/aggiungi', ['product_id' => $this->box->id, 'qty' => 1, 'mix' => [$this->camomilla->id => 10]])->assertRedirect('/carrello');

        $this->assertSame([$this->box->id => 2], session('cart'));
        $this->assertSame([$this->camomilla->id => 13, $this->detox->id => 7], session('cart_mix')['me:'.$this->box->id]);
        $this->get('/carrello')->assertOk()->assertSee('13 × Camomilla Luce di Stelle, 7 × Tisana Detox');

        // Dal carrello la quantità di una box non cambia (la composizione è legata alle box); si può solo togliere.
        $this->post('/carrello/riga', ['product_id' => $this->box->id, 'qty' => 3])->assertOk();
        $this->assertSame([$this->box->id => 2], session('cart'));
        $this->post('/carrello/riga', ['product_id' => $this->box->id, 'qty' => 0])->assertOk();
        $this->assertSame([], session('cart'));
        $this->assertSame([], session('cart_mix'));
    }

    public function test_the_product_page_shows_the_flavours_to_choose(): void
    {
        $this->actingAs($this->buyer($this->activeSponsor()));

        $this->get('/negozio/'.$this->box->slug)->assertOk()->assertSee('Componi la tua box')
            ->assertSee('name="mix['.$this->detox->id.']"', false)->assertSee('/ 200', false);
    }

    public function test_subscription_repeats_the_composition_and_the_customer_can_change_it(): void
    {
        $u = $this->buyer($this->activeSponsor());
        $subs = app(SubscriptionService::class);
        $sub = $subs->subscribe($u, [$this->box->id => 1], 'IT', $this->billing(), 0, [], null, 'card', 1, false, ['me:'.$this->box->id => [$this->detox->id => 10]]);
        $this->assertSame('10 × Tisana Detox', $sub->orders()->first()->items->first()->mixSummary());

        $this->actingAs($u);
        $this->post("/area/abbonamenti/{$sub->id}/box", ['key' => 'me:'.$this->box->id, 'mix' => [$this->detox->id => 2]])->assertSessionHasErrors('order');
        $this->post("/area/abbonamenti/{$sub->id}/box", ['key' => 'me:'.$this->box->id, 'mix' => [$this->detox->id => 2, $this->ginseng->id => 8]])->assertSessionHasNoErrors();
        $this->get('/area/abbonamenti')->assertOk()->assertSee('8 × Ginseng Amaro, 2 × Tisana Detox');

        $other = User::factory()->create();
        $this->actingAs($other)->post("/area/abbonamenti/{$sub->id}/box", ['key' => 'me:'.$this->box->id, 'mix' => [$this->detox->id => 10]])->assertNotFound();

        $subs->runCycle($sub->fresh(), now()->addMonth()->toImmutable());
        $last = $sub->orders()->latest('id')->first();
        $this->assertSame('8 × Ginseng Amaro, 2 × Tisana Detox', $last->items->first()->mixSummary());
    }

    public function test_admin_turns_a_product_into_a_mix_box(): void
    {
        $this->actingAs(User::factory()->role('admin_finance')->create());
        $p = $this->product('400-BOXMISTA', '196.72131148', ['name' => '400pz Box Tisane misto']);

        Livewire::test(EditProduct::class, ['record' => $p->getKey()])
            ->assertSee('Box componibile')
            ->fillForm(['mix_boxes' => 20, 'mix_box_pieces' => 20, 'mix_choices' => [(string) $this->ginseng->id, (string) $this->camomilla->id]])
            ->call('save')->assertHasNoFormErrors();

        $p->refresh();
        $this->assertTrue($p->isMix());
        $this->assertSame([$this->ginseng->id, $this->camomilla->id], $p->mixChoiceIds());
        $this->assertSame(400, $p->mixPieces());
    }

    public function test_a_flavour_used_by_a_box_cannot_be_deleted(): void
    {
        $this->assertFalse($this->detox->isDeletable());
        $this->assertTrue($this->product('S20-ALTRO', '0', ['active' => false])->isDeletable());
    }
}
