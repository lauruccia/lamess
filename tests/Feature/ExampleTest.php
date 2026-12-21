<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase; // la home legge i prodotti: serve il database di prova

    public function test_home_is_a_public_page_with_login_and_register(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Stop Time')
            ->assertSee('href="/accedi"', false)
            ->assertSee('href="/registrazione"', false);
    }

    public function test_home_shows_products_in_shop_position_order(): void
    {
        Product::create(['sku' => 'T-TISANA', 'name' => 'Tisana in fondo', 'slug' => 't-tisana', 'net_price' => '10.00', 'vat_rate' => '22', 'active' => true, 'sort_order' => 4000]);
        Product::create(['sku' => 'T-BOX', 'name' => 'Box in testa', 'slug' => 't-box', 'net_price' => '10.00', 'vat_rate' => '22', 'active' => true, 'sort_order' => 1010]);

        $this->get('/')->assertOk()->assertSeeInOrder(['Box in testa', 'Tisana in fondo']);
    }
}
