<?php

namespace Tests\Feature\Payouts;

use App\Domain\Access\Roles;
use App\Domain\Career\RankPalette;
use App\Filament\Resources\Contests\Pages\EditContest;
use App\Models\Contest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\NetworkDb;
use Tests\TestCase;

class TierSaveTest extends TestCase
{
    use NetworkDb;
    use RefreshDatabase;

    public function test_a_rank_contest_with_several_tiers_saves_from_the_edit_form(): void
    {
        $this->plan(['payout_mode' => 'on_request']);
        $this->actingAs(User::factory()->role(Roles::SUPER_ADMIN)->create());
        $c = Contest::create(['name' => 'Q', 'goal_type' => 'rank', 'tier_mode' => 'cumulative', 'scope' => 'direct', 'display_unit' => 'ky', 'tiers' => [['rank' => array_column(RankPalette::forPlan(), 'code')[0], 'amount' => 150]], 'starts_at' => now(), 'ends_at' => now()->addMonth(), 'active' => false]);
        $t = Livewire::test(EditContest::class, ['record' => $c->getKey()]);
        $t->fillForm(['tiers' => [['rank' => array_column(RankPalette::forPlan(), 'code')[0], 'amount' => 150, 'label' => ''], ['rank' => 'CRYSTAL', 'amount' => 600, 'label' => ''], ['rank' => array_column(RankPalette::forPlan(), 'code')[3], 'amount' => 1500, 'label' => '']]])->call('save')->assertHasNoFormErrors();
        $this->assertCount(3, $c->refresh()->tiers, json_encode($c->tiers));
    }
}
