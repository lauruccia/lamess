<?php

declare(strict_types=1);

namespace Tests\Feature\Points;

use App\Domain\Access\Roles;
use App\Domain\Features\Feature;
use App\Filament\Resources\LamessPointRequests\Pages\ListLamessPointRequests;
use App\Filament\Resources\LamessPoints\Pages\CreateLamessPoint;
use App\Filament\Resources\LamessPoints\Pages\EditLamessPoint;
use App\Models\LamessPoint;
use App\Models\LamessPointRequest;
use App\Models\User;
use App\Notifications\LamessPointRequestedAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Lamèss Point: mappa pubblica, modulo «Diventa Lamèss Point» e gestione dal back-office con geocoding. */
final class LamessPointTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->role(Roles::SUPER_ADMIN)->create();
    }

    private function openPage(): User
    {
        $owner = $this->owner();
        Feature::set('site.front.point', true, by: $owner);

        return $owner;
    }

    /** @param  array<string, mixed>  $attrs */
    private function point(array $attrs = []): LamessPoint
    {
        return LamessPoint::create($attrs + [
            'name' => 'Bar Centrale', 'address' => 'Via Roma 1', 'postcode' => '52100', 'city' => 'Arezzo', 'province' => 'AR', 'country' => 'IT',
            'latitude' => 43.4633, 'longitude' => 11.8796, 'active' => true,
        ]);
    }

    private function fakeGeocoder(?array $hit = ['lat' => '43.4700000', 'lon' => '11.8800000']): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response($hit === null ? [] : [$hit])]);
    }

    public function test_the_page_is_off_by_default_and_leaves_no_link_in_the_menu(): void
    {
        $this->get('/lamess-point')->assertRedirect('/');
        $this->get('/domande')->assertOk()->assertDontSee('href="/lamess-point"', false);
        $this->get('/contatti')->assertOk()->assertSee('mailto:info@lamess.it?subject=Richiesta%20Lam%C3%A8ss%20Point', false);
    }

    public function test_the_map_shows_only_active_points_with_coordinates_and_never_the_linked_consultant(): void
    {
        $this->openPage();
        $this->point(['name' => 'Bar Centrale', 'notes' => 'accordo riservato']);
        $this->point(['name' => 'Locale Spento', 'active' => false]);
        $this->point(['name' => 'Senza Coordinate', 'latitude' => null, 'longitude' => null]);
        $this->point(['name' => 'Café Genève', 'city' => 'Ginevra', 'country' => 'CH', 'latitude' => 46.2, 'longitude' => 6.14]);

        $this->get('/lamess-point')->assertOk()
            ->assertSee('Bar Centrale')->assertSee('Svizzera')
            ->assertDontSee('Locale Spento')->assertDontSee('Senza Coordinate')
            ->assertDontSee('accordo riservato')->assertDontSee('consultant')
            ->assertSee('/vendor/leaflet/leaflet.js', false)
            ->assertSee('id="diventa"', false);
        $this->get('/domande')->assertSee('href="/lamess-point"', false);
        $this->get('/contatti')->assertSee('/lamess-point#diventa', false);
    }

    public function test_without_points_the_page_invites_to_become_one(): void
    {
        $this->openPage();

        $this->get('/lamess-point')->assertOk()->assertSee('I primi Lamèss Point stanno arrivando.')->assertDontSee('/vendor/leaflet/leaflet.js', false);
    }

    public function test_a_become_a_point_request_is_saved_once_and_the_admins_are_notified(): void
    {
        $this->openPage();
        config(['lamess.mail_enabled' => true]);
        Notification::fake();
        $form = ['business_name' => 'Caffè Sole', 'contact_name' => 'Anna Neri', 'email' => 'Anna@Example.com', 'phone' => '333 1234567', 'city' => 'Siena', 'country' => 'IT', 'message' => 'Bar in centro', 'privacy' => '1'];

        $this->post('/lamess-point/richiesta', $form)->assertRedirect('/lamess-point#diventa')->assertSessionHas('point_request_sent');
        $this->post('/lamess-point/richiesta', $form)->assertRedirect('/lamess-point#diventa');

        $this->assertSame(1, LamessPointRequest::count());
        $r = LamessPointRequest::first();
        $this->assertSame('anna@example.com', $r->email);
        $this->assertSame('pending', $r->status);
        Notification::assertSentOnDemand(LamessPointRequestedAdmin::class);
        $this->followingRedirects()->post('/lamess-point/richiesta', ['website' => 'spam'] + $form)->assertSee('Abbiamo ricevuto la tua richiesta');
    }

    public function test_the_request_needs_the_privacy_consent_and_can_be_switched_off(): void
    {
        $owner = $this->openPage();
        $this->post('/lamess-point/richiesta', ['business_name' => 'X', 'contact_name' => 'Y', 'email' => 'y@example.com', 'phone' => '1', 'city' => 'Z', 'country' => 'IT'])
            ->assertSessionHasErrors('privacy');

        Feature::set('site.front.point_request', false, by: $owner);
        $this->get('/lamess-point')->assertOk()->assertDontSee('id="diventa"', false);
        $this->post('/lamess-point/richiesta', ['business_name' => 'X'])->assertNotFound();
        $this->assertSame(0, LamessPointRequest::count());
    }

    public function test_the_admin_creates_a_point_and_the_coordinates_come_from_the_address(): void
    {
        $this->fakeGeocoder();
        $this->actingAs($this->owner());

        Livewire::test(CreateLamessPoint::class)
            ->fillForm(['name' => 'Bar Piazza', 'address' => 'Piazza Grande 3', 'city' => 'Arezzo', 'country' => 'IT', 'active' => true])
            ->call('create')->assertHasNoFormErrors();

        $p = LamessPoint::firstOrFail();
        $this->assertEqualsWithDelta(43.47, $p->latitude, 0.0001);
        $this->assertEqualsWithDelta(11.88, $p->longitude, 0.0001);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'nominatim.openstreetmap.org') && str_contains(urldecode($request->url()), 'Piazza Grande 3'));
    }

    public function test_when_the_address_is_not_found_the_point_is_saved_without_coordinates(): void
    {
        $this->fakeGeocoder(null);
        $this->actingAs($this->owner());

        Livewire::test(CreateLamessPoint::class)
            ->fillForm(['name' => 'Bar Ignoto', 'address' => 'Via che non esiste', 'city' => 'Nessuna', 'country' => 'IT', 'active' => true])
            ->call('create')->assertHasNoFormErrors()->assertNotified('Coordinate non trovate');

        $this->assertFalse(LamessPoint::firstOrFail()->hasCoordinates());
    }

    public function test_changing_the_address_recomputes_the_coordinates_but_manual_ones_are_kept(): void
    {
        $this->fakeGeocoder();
        $this->actingAs($this->owner());
        $p = $this->point();

        Livewire::test(EditLamessPoint::class, ['record' => $p->id])->fillForm(['address' => 'Corso Italia 10'])->call('save')->assertHasNoFormErrors();
        $this->assertEqualsWithDelta(43.47, $p->refresh()->latitude, 0.0001);

        Livewire::test(EditLamessPoint::class, ['record' => $p->id])->fillForm(['address' => 'Corso Italia 12', 'latitude' => 43.5, 'longitude' => 11.9])->call('save')->assertHasNoFormErrors();
        $this->assertEqualsWithDelta(43.5, $p->refresh()->latitude, 0.0001);
        Http::assertSentCount(1);
    }

    public function test_a_request_becomes_a_hidden_point_with_one_click(): void
    {
        $this->actingAs($this->owner());
        $r = LamessPointRequest::create(['business_name' => 'Caffè Sole', 'contact_name' => 'Anna Neri', 'email' => 'anna@example.com', 'phone' => '333', 'city' => 'Siena', 'country' => 'IT', 'privacy_at' => now()]);

        Livewire::test(ListLamessPointRequests::class)->assertCanSeeTableRecords([$r])->callTableAction('createPoint', $r);

        $p = LamessPoint::firstOrFail();
        $this->assertSame('Caffè Sole', $p->name);
        $this->assertFalse($p->active);
        $this->assertSame('accepted', $r->refresh()->status);
        $this->assertSame($p->id, $r->lamess_point_id);
    }
}
