<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Domain\Customers\ShippingAddressBook;
use App\Models\Order;
use App\Models\Profile;
use App\Models\ShippingRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** Checkout: dati di fatturazione salvati prima di confermare, indirizzo bloccato, modulo conservato quando il cliente esce. */
final class CheckoutBillingLockTest extends TestCase
{
    use RefreshDatabase;
    use ShopDb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan();
        $this->shipping('10.00');
        $this->openPeriod(now('Europe/Rome')->format('Y-m'));
    }

    private function form(array $over = []): array
    {
        return $over + $this->billing() + ['payment_method' => 'transfer', 'privacy' => '1', 'subscribe' => 'none'];
    }

    public function test_confirm_is_disabled_and_the_order_refused_until_the_billing_data_are_saved(): void
    {
        $user = $this->buyer($this->activeSponsor());
        Profile::where('user_id', $user->id)->update(['address' => null, 'city' => null, 'zip' => null, 'tax_code' => null]);
        $p = $this->product('A', '100.00');

        $html = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('data-save-billing', $html);
        $this->assertStringNotContainsString('Avanti', $html);
        foreach (['/area/checkout/spedizione', '/area/checkout/pagamento', '/area/checkout/riepilogo'] as $later) {
            $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get($later)->assertRedirect('/area/checkout');
        }

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout', $this->form())->assertSessionHasErrors('order');
        $this->assertSame(0, Order::count());
    }

    public function test_saving_the_data_stores_them_in_the_profile_and_unlocks_the_confirm_button(): void
    {
        $user = $this->buyer($this->activeSponsor());
        Profile::where('user_id', $user->id)->update(['address' => null, 'city' => null, 'zip' => null, 'tax_code' => null]);
        $p = $this->product('A', '100.00');

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout/dati', $this->form(['payment_method' => 'card', 'subscribe' => 'monthly']))
            ->assertRedirect('/area/checkout/spedizione')->assertSessionHasNoErrors();

        $this->assertSame('Via Roma 1', $user->profile->refresh()->address);
        $html = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('Avanti', $html);
        $this->assertStringContainsString('name="address" value="Via Roma 1" readonly', $html);
        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout/spedizione')->assertOk();
    }

    public function test_the_saved_billing_address_cannot_be_changed_from_the_checkout(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00');

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout', $this->form(['address' => 'Via Falsa 99', 'city' => 'Altrove']))->assertRedirect();

        $this->assertSame('Via Roma 1', Order::firstOrFail()->billing['address']);
        $this->assertSame('Via Roma 1', $user->profile->refresh()->address);
    }

    public function test_with_complete_registration_data_all_billing_fields_are_locked_and_the_invoice_uses_them(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00');
        $saved = $user->profile->refresh();

        $html = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<select name="type"[^>]*disabled[^>]*hidden/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*readonly[^>]*name="first_name"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*readonly[^>]*name="tax_code"/', $html);

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout', $this->form(['type' => 'company', 'last_name' => 'Verdi', 'tax_code' => 'FALSO', 'company_name' => 'Finta Srl', 'vat_number' => '01234567890']))->assertRedirect();

        $billing = Order::firstOrFail()->billing;
        $this->assertSame($saved->last_name, $billing['last_name']);
        $this->assertSame($saved->tax_code, $billing['tax_code']);
        $this->assertSame('private', $billing['type']);
        $this->assertSame($saved->last_name, $user->profile->refresh()->last_name);
    }

    public function test_foreign_customer_can_save_billing_and_checkout_without_a_tax_code(): void
    {
        config(['lamess.shop_countries' => ['IT', 'NL']]);
        ShippingRate::create(['country_code' => 'NL', 'amount_net' => '15.00', 'vat_rate' => '22.00']);
        $user = $this->buyer($this->activeSponsor());
        Profile::where('user_id', $user->id)->update(['address' => null, 'city' => null, 'zip' => null, 'tax_code' => null, 'country_code' => 'NL']);
        $p = $this->product('A', '100.00');
        $nl = ['country' => 'NL', 'tax_code' => '', 'zip' => '1012 AB', 'city' => 'Amsterdam', 'address' => 'Damrak 1', 'province' => ''];

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1], 'checkout_country' => 'NL'])->post('/area/checkout/dati', $this->form($nl))
            ->assertRedirect('/area/checkout/spedizione')->assertSessionHasNoErrors();
        $this->actingAs($user)->withSession(['cart' => [$p->id => 1], 'checkout_country' => 'NL'])->post('/area/checkout', $this->form($nl))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('NL', Order::firstOrFail()->country_code);
    }

    public function test_italian_checkout_marks_the_tax_code_as_required_and_foreign_does_not(): void
    {
        config(['lamess.shop_countries' => ['IT', 'NL']]);
        $user = $this->buyer($this->activeSponsor());
        Profile::where('user_id', $user->id)->update(['address' => null, 'city' => null, 'zip' => null, 'tax_code' => null]);
        $p = $this->product('A', '100.00');

        $it = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*required[^>]*name="tax_code"/', $it);
        $nl = $this->actingAs($user)->withSession(['cart' => [$p->id => 1], 'checkout_country' => 'NL'])->get('/area/checkout')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*required[^>]*name="tax_code"/', $nl);
    }

    public function test_the_country_of_the_locked_billing_address_can_be_changed_from_the_checkout(): void
    {
        config(['lamess.shop_countries' => ['IT', 'NL']]);
        ShippingRate::create(['country_code' => 'NL', 'amount_net' => '15.00', 'vat_rate' => '22.00']);
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00');
        $this->assertSame('IT', $user->profile->country_code ?: 'IT');

        $html = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<select name="country"[^>]*data-country-reload/', $html);

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout/nazione', ['country' => 'NL', 'ship_to' => 'billing'])
            ->assertSessionHas('checkout_country', 'NL');
        $this->assertSame('NL', $user->profile->refresh()->country_code);
    }

    public function test_incomplete_data_must_be_saved_before_the_order(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $user->profile->update(['tax_code' => null]);
        $p = $this->product('A', '100.00');

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout', $this->form(['tax_code' => 'RSSMRA80A01H501U']))->assertSessionHasErrors('order');
        $this->assertSame(0, Order::count());
    }

    public function test_leaving_to_connect_kmoney_keeps_the_choices_and_they_are_restored_on_return(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00', ['kmoney_percent' => 100]);

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])
            ->post('/area/checkout/kmoney', $this->form(['payment_method' => 'kmoney', 'subscribe' => 'monthly', 'ship_to' => 'new', 'ship_address' => 'Via Mare 5', 'ship_city' => 'Scilla', 'ship_zip' => '89058']))
            ->assertRedirect('/area/kmoney/collega');

        $html = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout/pagamento')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="payment_method" value="kmoney" checked/', $html);
        $this->assertMatchesRegularExpression('/name="subscribe" value="monthly" checked/', $html);
        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout/spedizione')->assertOk()->assertSee('value="Via Mare 5"', false);
    }

    public function test_each_step_has_its_own_page_and_the_final_one_resends_everything(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00');
        $cart = ['cart' => [$p->id => 1]];

        $this->actingAs($user)->withSession($cart)->get('/area/checkout?nuovo=1')->assertOk()->assertSee('Fatturazione')->assertDontSee('Come vuoi pagare')->assertDontSee('id="confirm-order"', false);
        $this->post('/area/checkout/passo/1', $this->billing())->assertRedirect('/area/checkout/spedizione');
        $this->get('/area/checkout/spedizione')->assertOk()->assertSee('Spedizione')->assertDontSee('Come vuoi pagare');
        $this->post('/area/checkout/passo/2', ['ship_to' => 'billing'])->assertRedirect('/area/checkout/pagamento');
        $this->get('/area/checkout/riepilogo')->assertRedirect('/area/checkout/pagamento');
        $this->post('/area/checkout/passo/3', [])->assertRedirect('/area/checkout/pagamento')->assertSessionHasErrors(['payment_method', 'subscribe']);
        $this->post('/area/checkout/passo/3', ['payment_method' => 'transfer', 'subscribe' => 'none'])->assertRedirect('/area/checkout/riepilogo');

        $html = $this->get('/area/checkout/riepilogo')->assertOk()->assertSee('Riepilogo e conferma')->assertSee('Bonifico bancario')->assertSee('Ordine singolo')->assertDontSee('Come vuoi pagare')->getContent();
        $this->assertStringContainsString('name="payment_method" value="transfer"', $html);
        $this->assertStringContainsString('id="confirm-order"', $html);

        $this->post('/area/checkout', ['payment_method' => 'transfer', 'subscribe' => 'none', 'privacy' => '1'] + $this->billing())->assertRedirect();
        $this->assertSame(1, Order::count());
    }

    public function test_with_kmoney_the_final_step_and_the_order_have_free_shipping(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00', ['kmoney_percent' => 100]);

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout/passo/2', ['ship_to' => 'billing']);
        $this->post('/area/checkout/passo/3', ['payment_method' => 'kmoney', 'subscribe' => 'none'])->assertRedirect('/area/checkout/riepilogo');
        $html = $this->get('/area/checkout/riepilogo')->assertOk()->getContent();

        // Nel riepilogo il metodo è un campo nascosto: lo script deve leggerlo da lì, non solo dai radio.
        $this->assertStringContainsString('type="hidden" name="payment_method" value="kmoney"', $html);
        $this->assertStringContainsString('<div data-km-free-off  hidden >', $html);
        $this->assertStringContainsString('input[type=hidden][name=payment_method]', (string) file_get_contents(public_path('js/lamess-shop.js')));

        $this->post('/area/checkout', ['payment_method' => 'kmoney', 'subscribe' => 'none', 'privacy' => '1'] + $this->billing())->assertRedirect();
        $order = Order::firstOrFail();
        $this->assertEqualsWithDelta(0, (float) $order->shipping_net, 0.001);
        $this->assertEqualsWithDelta((float) $order->total, (float) $order->kmoney_amount, 0.001);
    }

    public function test_nothing_is_preselected_on_the_payment_page(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00');

        $html = $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->get('/area/checkout/pagamento')->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/name="payment_method"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="subscribe"[^>]*checked/', $html);
        $this->assertStringContainsString('Come vuoi riceverla', $html);
    }

    public function test_the_order_needs_an_explicit_delivery_choice(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $p = $this->product('A', '100.00');
        $form = $this->form();
        unset($form['subscribe']);

        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]])->post('/area/checkout', $form)->assertSessionHasErrors('subscribe');
        $this->assertSame(0, Order::count());
    }

    public function test_the_shipping_step_accepts_a_saved_address_and_a_new_one_and_refuses_bad_choices(): void
    {
        $user = $this->buyer($this->activeSponsor());
        $other = $this->buyer();
        $p = $this->product('A', '100.00');
        $mine = app(ShippingAddressBook::class)->add($user, ['address' => 'Via Mare 5', 'city' => 'Scilla', 'zip' => '89058', 'country_code' => 'IT']);
        $foreign = app(ShippingAddressBook::class)->add($other, ['address' => 'Via Altrui 1', 'city' => 'Roma', 'zip' => '00100', 'country_code' => 'IT']);
        $this->actingAs($user)->withSession(['cart' => [$p->id => 1]]);

        $this->post('/area/checkout/passo/2', ['ship_to' => (string) $mine->id])->assertRedirect('/area/checkout/pagamento')->assertSessionHasNoErrors();
        $this->post('/area/checkout/passo/2', ['ship_to' => (string) $foreign->id])->assertRedirect('/area/checkout/spedizione')->assertSessionHasErrors('ship_to');
        $this->post('/area/checkout/passo/2', ['ship_to' => 'new', 'ship_address' => 'Via Nuova 2'])->assertRedirect('/area/checkout/spedizione')->assertSessionHasErrors(['ship_city', 'ship_zip']);
        $this->post('/area/checkout/passo/2', ['ship_to' => 'new', 'ship_address' => 'Via Nuova 2', 'ship_city' => 'Reggio', 'ship_zip' => '89100'])->assertRedirect('/area/checkout/pagamento');
        $this->get('/area/checkout/spedizione')->assertOk();

        $this->post('/area/checkout/passo/2', ['ship_to' => (string) $mine->id]);
        $this->post('/area/checkout/passo/3', ['payment_method' => 'transfer', 'subscribe' => 'none'])->assertRedirect('/area/checkout/riepilogo');
        $this->get('/area/checkout/riepilogo')->assertOk()->assertSee('Via Mare 5')->assertSee('name="ship_to" value="'.$mine->id.'"', false);
    }
}
