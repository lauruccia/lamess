<?php

declare(strict_types=1);

namespace Tests\Feature\Onboarding;

use App\Domain\Customers\CustomerService;
use App\Domain\Features\Feature;
use App\Domain\Network\ConsultantConversion;
use App\Domain\Onboarding\IvdService;
use App\Filament\Resources\Consultants\Pages\EditConsultant;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Consultant;
use App\Models\IvdContract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\OnboardingDb;
use Tests\TestCase;

/** «Diventa incaricato» nel menu dell'area e in cima alla panoramica: lo vede ogni cliente, privato o azienda, non chi è già Incaricato. */
final class BecomeConsultantVisibilityTest extends TestCase
{
    use OnboardingDb, RefreshDatabase;

    private const LINK = 'href="/area/diventa-incaricato"';

    private function client(?string $type): User
    {
        $user = User::factory()->create(['name' => 'Anna Bianchi']);
        if ($type !== null) {
            $user->profile()->create(['type' => $type, 'first_name' => 'Anna', 'last_name' => 'Bianchi', 'company_name' => 'Acme Srl', 'vat_number' => '02507740518']);
        }

        return $user;
    }

    public function test_a_private_client_finds_it_in_the_menu_and_on_the_overview(): void
    {
        $user = $this->client('private');

        $this->actingAs($user)->get('/area/ordini')->assertOk()->assertSee(self::LINK, false);
        $html = (string) $this->actingAs($user)->get('/area')->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, self::LINK), 'menu, pulsante in cima e riquadro');
    }

    public function test_an_account_without_profile_sees_it_and_can_send_the_request(): void
    {
        $user = $this->client(null);

        $this->actingAs($user)->get('/area')->assertOk()->assertSee(self::LINK, false);
        $this->actingAs($user)->post('/area/diventa-incaricato', ['tax_code' => 'BNCNNA85C41H501Z', 'birth_date' => '1985-03-01', 'birth_place' => 'Roma', 'address' => 'Via Po 2', 'city' => 'Roma', 'zip' => '00100', 'accept' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/area/diventa-incaricato');

        $this->assertSame('awaiting_signature', IvdContract::where('user_id', $user->id)->sole()->status);
    }

    public function test_a_company_applies_with_its_legal_representative_and_signs(): void
    {
        Storage::fake();
        $user = $this->client('company');
        $form = ['tax_code' => '02507740518', 'birth_date' => '1985-03-01', 'birth_place' => 'Roma', 'address' => 'Via Po 2', 'city' => 'Roma', 'zip' => '00100', 'accept' => '1'];

        $this->actingAs($user)->get('/area')->assertOk()->assertSee(self::LINK, false);
        $this->get('/area/diventa-incaricato')->assertOk()->assertSee('rappresentante legale')->assertSee('value="02507740518"', false);
        $this->post('/area/diventa-incaricato', ['first_name' => ''] + $form)->assertSessionHasErrors('first_name');
        $this->post('/area/diventa-incaricato', ['first_name' => 'Anna', 'last_name' => 'Bianchi'] + $form)->assertSessionHasNoErrors();

        $contract = IvdContract::where('user_id', $user->id)->sole();
        $svc = app(IvdService::class);
        $signed = $svc->sign($contract, $this->otpOf((string) $svc->requestSignature($contract)->hint));
        $this->assertSame('Acme Srl', $signed->consultant->name);
        $this->assertSame('02507740518', $signed->consultant->person_key);
        $this->assertSame('vat_holder', $signed->consultant->refresh()->fiscal_regime);
        $html = view('pdf.ivd-letter', ['contract' => $signed, 'profile' => $user->profile()->first(), 'consultant' => $signed->consultant, 'sponsor' => null, 'signedAt' => now()])->render();
        $this->assertStringContainsString('Anna Bianchi, rappresentante legale', $html);
    }

    public function test_the_admin_can_promote_a_company_from_the_customer_list(): void
    {
        $admin = User::factory()->role('super_admin')->create();
        $user = $this->client('company');
        $customer = app(CustomerService::class)->ensureCustomer($user, null);

        Livewire::actingAs($admin)->test(ListCustomers::class)->assertTableActionVisible('promote', $customer);
        $consultant = app(ConsultantConversion::class)->promoteToConsultant($user->fresh(), null, 'prova');

        $this->assertSame(['Acme Srl', '02507740518', 'vat_holder'], [$consultant->name, $consultant->person_key, $consultant->refresh()->fiscal_regime]);
    }

    public function test_editing_a_company_consultant_keeps_the_company_name(): void
    {
        $admin = User::factory()->role('super_admin')->create();
        $consultant = app(ConsultantConversion::class)->promoteToConsultant($this->client('company'), null, 'prova');

        Livewire::actingAs($admin)->test(EditConsultant::class, ['record' => $consultant->id])->fillForm(['last_name' => 'Verdi'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('Acme Srl', $consultant->refresh()->name);
        $this->assertSame('Verdi', $consultant->user->profile->last_name);
    }

    public function test_editing_a_company_customer_keeps_the_legal_representative(): void
    {
        $user = $this->client('company');
        $user->profile->update(['birth_date' => '1985-03-01', 'birth_place' => 'Roma']);
        $customer = app(CustomerService::class)->ensureCustomer($user, null);

        Livewire::actingAs(User::factory()->role('super_admin')->create())->test(EditCustomer::class, ['record' => $customer->id])
            ->fillForm(['phone' => '3331234567'])->call('save')->assertHasNoFormErrors();

        $profile = $user->profile()->first();
        $this->assertSame(['3331234567', 'Anna', 'Bianchi', '1985-03-01', 'Roma'], [$profile->phone, $profile->first_name, $profile->last_name, $profile->birth_date?->format('Y-m-d'), $profile->birth_place]);
    }

    public function test_consultants_do_not_see_it(): void
    {
        $user = $this->client('private');
        Consultant::create(['code' => 'LM00001', 'referral_code' => 'ANNA0001', 'name' => 'Anna Bianchi', 'user_id' => $user->id, 'status' => 'active', 'since' => now()]);
        $this->actingAs($user->fresh())->get('/area')->assertOk()->assertDontSee(self::LINK, false);
    }

    public function test_the_switch_hides_every_entry_point(): void
    {
        Feature::set('area.menu.diventa', false, by: User::factory()->role('super_admin')->create());

        $this->actingAs($this->client('private'))->get('/area')->assertOk()->assertDontSee(self::LINK, false);
    }
}
