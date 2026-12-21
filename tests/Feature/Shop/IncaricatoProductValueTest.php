<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Consultant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** Nel negozio solo gli Incaricati vedono quanti clienti e per quanti mesi vale un prodotto; i clienti no. */
final class IncaricatoProductValueTest extends TestCase
{
    use RefreshDatabase;
    use ShopDb;

    private function incaricato(string $status = 'active'): User
    {
        $user = User::factory()->create();
        Consultant::create(['code' => 'LM09001', 'name' => 'Incaricata', 'user_id' => $user->id, 'status' => $status, 'since' => now(), 'onboarding_complete' => true]);

        return $user;
    }

    public function test_incaricato_sees_clients_and_months_on_catalog_and_product_page(): void
    {
        $p = $this->product('BOX', '100.00', ['name' => 'Box prova', 'customer_count' => 2, 'customer_validity_months' => 12, 'months_per_piece' => true]);
        $this->actingAs($this->incaricato());

        $this->get('/negozio')->assertOk()->assertSee('2 clienti · 12 mesi');
        $this->get('/negozio/'.$p->slug)->assertOk()->assertSee('Per te Incaricato')->assertSee('2 clienti · 12 mesi')->assertSee('i mesi si sommano per ogni pezzo');
    }

    public function test_empty_values_show_the_defaults_in_singular(): void
    {
        $p = $this->product('T', '10.00', ['name' => 'Tisana']);
        $this->actingAs($this->incaricato());

        $this->get('/negozio/'.$p->slug)->assertOk()->assertSee('1 cliente · 1 mese');
    }

    public function test_customers_and_former_incaricati_do_not_see_it(): void
    {
        $p = $this->product('BOX', '100.00', ['name' => 'Box prova', 'customer_count' => 2, 'customer_validity_months' => 12]);

        $this->actingAs(User::factory()->create());
        $this->get('/negozio')->assertOk()->assertDontSee('12 mesi');
        $this->get('/negozio/'.$p->slug)->assertOk()->assertDontSee('Per te Incaricato')->assertDontSee('12 mesi');

        $this->actingAs($this->incaricato('terminated'));
        $this->get('/negozio/'.$p->slug)->assertOk()->assertDontSee('Per te Incaricato');
    }
}
