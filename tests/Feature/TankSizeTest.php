<?php

namespace Tests\Feature;

use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Run against a throwaway database, never the live one — see CreditTest.
 */
class TankSizeTest extends TestCase
{
    use RefreshDatabase;

    private const SIZES = ['ms' => 20000, 'hsd' => 25000.5, 'speed' => null];

    private User $owner;
    private User $manager;
    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner   = User::create(['type' => 'user', 'name' => 'Owner', 'email' => 'o@x.in', 'contact' => '9000000000', 'password' => 'secret']);
        $this->station = Station::create(['user_id' => $this->owner->id, 'name' => 'Station A']);
        $this->manager = User::create(['type' => 'sub_user', 'parent_user_id' => $this->owner->id, 'station_id' => $this->station->id, 'name' => 'Mgr A', 'email' => 'a@x.in', 'contact' => '9000000001', 'password' => 'secret']);
    }

    public function test_sizes_are_empty_until_the_manager_saves_them(): void
    {
        Sanctum::actingAs($this->manager);
        $this->getJson('/api/settings/tank-sizes')->assertOk()
            ->assertJsonPath('data.tank_sizes', ['ms' => null, 'hsd' => null, 'speed' => null]);

        $this->putJson('/api/settings/tank-sizes', self::SIZES)->assertOk();
        $this->getJson('/api/settings/tank-sizes')->assertOk()
            ->assertJsonPath('data.tank_sizes.ms', 20000)
            ->assertJsonPath('data.tank_sizes.hsd', 25000.5)
            ->assertJsonPath('data.tank_sizes.speed', null);
    }

    public function test_owner_can_view_but_not_change_sizes(): void
    {
        Sanctum::actingAs($this->manager);
        $this->putJson('/api/settings/tank-sizes', self::SIZES)->assertOk();

        Sanctum::actingAs($this->owner);
        $this->getJson("/api/settings/tank-sizes?station_id={$this->station->id}")->assertOk()
            ->assertJsonPath('data.tank_sizes.ms', 20000);
        $this->putJson('/api/settings/tank-sizes', self::SIZES)->assertStatus(403);
    }

    public function test_another_owner_cannot_see_the_station(): void
    {
        $other = User::create(['type' => 'user', 'name' => 'Other', 'email' => 'z@x.in', 'contact' => '9000000009', 'password' => 'secret']);
        Sanctum::actingAs($other);
        $this->getJson("/api/settings/tank-sizes?station_id={$this->station->id}")->assertStatus(422);
    }

    public function test_invalid_sizes_are_rejected(): void
    {
        Sanctum::actingAs($this->manager);
        foreach ([0, -5, 'abc', 100000000] as $bad) {
            $this->putJson('/api/settings/tank-sizes', ['ms' => $bad, 'hsd' => null, 'speed' => null])
                ->assertStatus(422)->assertJsonValidationErrors('ms');
        }
    }
}
