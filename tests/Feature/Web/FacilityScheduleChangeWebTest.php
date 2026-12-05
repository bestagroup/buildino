<?php

namespace Tests\Feature\Web;

use App\Models\BuildingFacility;
use App\Models\FacilityReservation;
use App\Models\UnitOwnership;
use App\Models\User;
use Database\Seeders\AccessScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FacilityScheduleChangeWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_must_review_current_bookings_and_owner_cannot_confirm(): void
    {
        $this->seed(AccessScenarioSeeder::class);
        $owner = User::where('email', 'role.owner@buildino.local')->firstOrFail();
        $manager = User::where('email', 'role.building@buildino.local')->firstOrFail();
        $unit = UnitOwnership::where('user_id', $owner->id)->firstOrFail()->unit;
        $facility = BuildingFacility::create(['building_id' => $unit->floor->block->building_id, 'title' => 'سالن', 'code' => 'RESCHEDULE', 'type' => 'gym', 'is_active' => true]);
        $date = now()->addDays(2);
        $schedule = $facility->facilitySchedules()->create(['day_of_week' => $date->dayOfWeek, 'start_time' => '09:00', 'end_time' => '14:00', 'is_active' => true]);
        $slot = $schedule->facilityTimeSlots()->create(['start_time' => '10:00', 'end_time' => '11:00', 'capacity' => 3, 'is_active' => true]);
        $reservation = FacilityReservation::create(['uuid' => (string) str()->uuid(), 'building_facility_id' => $facility->id, 'facility_time_slot_id' => $slot->id,
            'unit_id' => $unit->id, 'user_id' => $owner->id, 'reservation_date' => $date->toDateString(), 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'confirmed']);
        $url = "/api/v1/facilities/{$facility->id}/schedules/{$schedule->id}/time-slots/{$slot->id}";
        $data = ['start_time' => '11:00', 'end_time' => '12:00'];
        Sanctum::actingAs($manager);
        $preview = $this->patchJson($url, $data)->assertConflict()->assertJsonPath('code', 'FACILITY_SCHEDULE_CONFIRMATION_REQUIRED')->json('change');
        $data += ['confirmation_token' => $preview['token'], 'reservation_moves' => [['id' => $reservation->id, 'facility_time_slot_id' => $slot->id, 'reservation_date' => $date->toDateString()]]];
        Sanctum::actingAs($owner);
        $this->patchJson($url, $data)->assertForbidden();
        Sanctum::actingAs($manager);
        $this->patchJson($url, $data)->assertOk();
        $this->assertSame('11:00', substr($reservation->fresh()->start_time, 0, 5));
        $this->assertDatabaseHas('financial_audit_logs', ['user_id' => $manager->id, 'entity_id' => $reservation->id]);
    }
}
