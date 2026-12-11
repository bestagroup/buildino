<?php

namespace Tests\Unit\Domain;

use App\Enums\ReservationStatus;
use App\Models\BuildingFacility;
use App\Models\FacilityReservation;
use App\Models\FinancialAuditLog;
use App\Services\FacilityAvailabilityService;
use App\Services\FacilityConfigurationService;
use App\Services\FacilityReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesBuildingDomainData;
use Tests\TestCase;

class FacilityScheduleChangeTest extends TestCase
{
    use CreatesBuildingDomainData, RefreshDatabase;

    private function scenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00'));
        $graph = $this->createBuildingGraph();
        $user = $this->createUser();
        $facility = BuildingFacility::create(['building_id' => $graph['building']->id,
            'title' => 'Gym', 'code' => 'CHANGE', 'type' => 'gym', 'capacity' => 5, 'is_active' => true]);
        $schedule = $facility->facilitySchedules()->create(['day_of_week' => 0, 'start_time' => '09:00', 'end_time' => '15:00', 'is_active' => true]);
        $slot = $schedule->facilityTimeSlots()->create(['start_time' => '10:00', 'end_time' => '11:00', 'capacity' => 2, 'price' => 1000, 'is_active' => true]);
        $reservation = FacilityReservation::create(['uuid' => (string) str()->uuid(), 'building_facility_id' => $facility->id,
            'facility_time_slot_id' => $slot->id, 'unit_id' => $graph['unit']->id, 'user_id' => $user->id,
            'reservation_date' => '2026-12-06', 'start_time' => '10:00', 'end_time' => '11:00',
            'price' => 900, 'final_amount' => 900, 'status' => 'confirmed']);

        return [$facility, $schedule, $slot, $reservation, $user];
    }

    public function test_elapsed_reservation_is_immutable_and_archived_without_deletion(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 11:00:00', $facility->building->timezone ?: config('app.timezone')));
        $this->assertTrue($reservation->hasElapsed());
        $this->invalid(fn () => $reservation->update(['reservation_date' => '2026-12-20']));
        $reservation->refresh();
        $this->invalid(fn () => $reservation->delete());
        $this->artisan('domain:expire-facility-reservations')->assertSuccessful();
        $this->assertSame(ReservationStatus::Completed, $reservation->fresh()->status);
        $this->assertSame(900, $reservation->fresh()->final_amount);
    }

    public function test_elapsed_reservation_cannot_be_paid_approved_rejected_or_force_cancelled(): void
    {
        [$facility, , , $reservation, $actor] = $this->scenario();
        $reservation->update(['status' => ReservationStatus::Pending]);
        $this->travelTo(CarbonImmutable::parse('2026-12-06 11:00:00', $facility->building->timezone));
        $service = app(FacilityReservationService::class);
        $this->invalid(fn () => $service->approve($reservation, $actor));
        $this->invalid(fn () => $service->reject($reservation, $actor));
        $this->invalid(fn () => $service->cancel($reservation, $actor, 'Expired', true));
        $this->invalid(fn () => app(\App\Services\Facility\FacilityWalletPaymentService::class)->pay(
            $reservation, $actor, \App\Enums\FacilityWalletPayerSource::UnitWallet
        ));
        $this->assertSame(ReservationStatus::Pending, $reservation->fresh()->status);
        $this->assertDatabaseCount('reservation_cancellations', 0);
        $this->assertDatabaseCount('reservation_wallet_payments', 0);
    }

    public function test_payment_hold_expires_and_releases_capacity_without_waiting_for_scheduler(): void
    {
        [$facility, , $slot, $existing, $actor] = $this->scenario();
        $facility->update(['requires_payment' => true]);
        config(['facility_booking.payment_timeout_minutes' => 5]);
        $pending = app(FacilityReservationService::class)->create([
            'building_facility_id'=>$facility->id, 'facility_time_slot_id'=>$slot->id,
            'unit_id'=>$existing->unit_id, 'user_id'=>$actor->id, 'reservation_date'=>'2026-12-06',
        ]);
        $this->assertSame(ReservationStatus::PaymentPending, $pending->status);
        $this->assertTrue($pending->expires_at->equalTo(now()->addMinutes(5)));
        $this->travel(5)->minutes();
        $availability = app(FacilityAvailabilityService::class)->forDate($facility->fresh(), '2026-12-06');
        $this->assertSame(1, $availability['slots'][0]['reserved_count']);
        $this->invalid(fn () => app(\App\Services\Facility\FacilityWalletPaymentService::class)->pay($pending, $actor, \App\Enums\FacilityWalletPayerSource::UnitWallet));
        $this->artisan('domain:expire-facility-reservations')->assertSuccessful();
        $this->assertSame(ReservationStatus::Expired, $pending->fresh()->status);
    }

    private function preview(callable $action): array
    {
        try {
            $action();
            $this->fail('A confirmation preview is required');
        } catch (HttpResponseException $exception) {
            $this->assertSame(409, $exception->getResponse()->getStatusCode());

            return $exception->getResponse()->getData(true)['change'];
        }
    }

    private function consent(array $preview): array
    {
        return ['confirmation_token' => $preview['token'], 'reservation_moves' => collect($preview['reservations'])->map(fn ($row) => [
            'id' => $row['id'], 'reservation_date' => $row['reservation_date'], 'facility_time_slot_id' => $row['facility_time_slot_id'],
        ])->all()];
    }

    private function invalid(callable $action): void
    {
        try {
            $action();
            $this->fail('The invalid move must be rejected');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_slot_edit_requires_consent_and_updates_snapshot_without_changing_money(): void
    {
        [$facility, $schedule, $slot, $reservation, $actor] = $this->scenario();
        $service = app(FacilityConfigurationService::class);
        $data = ['start_time' => '11:00', 'end_time' => '12:00', 'price' => 2000];
        $preview = $this->preview(fn () => $service->updateTimeSlot($slot, $data, $actor));
        $this->assertSame('10:00', substr($slot->fresh()->start_time, 0, 5));
        $this->assertSame('10:00', substr($reservation->fresh()->start_time, 0, 5));
        $service->updateTimeSlot($slot, $data + $this->consent($preview), $actor);
        $reservation->refresh();
        $this->assertSame('11:00', substr($reservation->start_time, 0, 5));
        $this->assertSame(900, $reservation->final_amount);
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertDatabaseHas('financial_audit_logs', ['entity_id' => $reservation->id, 'user_id' => $actor->id, 'action' => 'facility.reservation.rescheduled']);
        $availability = app(FacilityAvailabilityService::class)->forDate($facility->fresh(), '2026-12-06');
        $this->assertSame('11:00', substr($availability['slots'][0]['start_time'], 0, 5));
        $this->assertSame(1, $availability['slots'][0]['reserved_count']);
        $created = app(FacilityReservationService::class)->create(['building_facility_id' => $facility->id,
            'facility_time_slot_id' => $slot->id, 'unit_id' => $reservation->unit_id, 'user_id' => $reservation->user_id,
            'reservation_date' => '2026-12-06', 'start_time' => '10:00', 'end_time' => '11:00']);
        $this->assertSame('11:00', substr($created->start_time, 0, 5));
    }

    public function test_schedule_shift_updates_day_and_slots_only_after_consent(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $service = app(FacilityConfigurationService::class);
        $data = ['day_of_week' => 1, 'start_time' => '10:00', 'end_time' => '16:00'];
        $preview = $this->preview(fn () => $service->updateSchedule($schedule, $data));
        $this->assertSame('2026-12-07', $preview['reservations'][0]['reservation_date']);
        $this->assertSame(0, $schedule->fresh()->day_of_week);
        $service->updateSchedule($schedule, $data + $this->consent($preview));
        $this->assertSame('2026-12-07', $reservation->fresh()->reservation_date->toDateString());
        $this->assertSame('11:00', substr($slot->fresh()->start_time, 0, 5));
        $this->assertFalse(app(FacilityAvailabilityService::class)->forDate($facility->fresh(), '2026-12-06')['manual_allowed']);
    }

    public function test_disabling_day_requires_explicit_active_replacement_and_preserves_history(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $history = $reservation->replicate();
        $history->uuid = (string) str()->uuid();
        $history->reservation_date = '2026-11-29';
        $history->save();
        $targetSchedule = $facility->facilitySchedules()->create(['day_of_week' => 1, 'start_time' => '12:00', 'end_time' => '14:00', 'is_active' => true]);
        $target = $targetSchedule->facilityTimeSlots()->create(['start_time' => '12:00', 'end_time' => '13:00', 'capacity' => 2, 'is_active' => true]);
        $service = app(FacilityConfigurationService::class);
        $preview = $this->preview(fn () => $service->updateSchedule($schedule, ['is_active' => false]));
        $this->assertCount(1, $preview['reservations']);
        $this->assertNull($preview['reservations'][0]['facility_time_slot_id']);
        $data = ['is_active' => false] + $this->consent($preview);
        $this->invalid(fn () => $service->updateSchedule($schedule, $data));
        $data['reservation_moves'][0] = ['id' => $reservation->id, 'reservation_date' => '2026-12-07', 'facility_time_slot_id' => $target->id];
        $service->updateSchedule($schedule, $data);
        $this->assertFalse($schedule->fresh()->is_active);
        $this->assertSame($target->id, $reservation->fresh()->facility_time_slot_id);
        $this->assertSame($slot->id, $history->fresh()->facility_time_slot_id);
        $this->assertSame('10:00', substr($history->fresh()->start_time, 0, 5));
    }

    public function test_new_booking_invalidates_consent_and_no_partial_change_is_written(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $service = app(FacilityConfigurationService::class);
        $data = ['start_time' => '11:00', 'end_time' => '12:00'];
        $first = $this->preview(fn () => $service->updateTimeSlot($slot, $data));
        $second = $reservation->replicate();
        $second->uuid = (string) str()->uuid();
        $second->save();
        $next = $this->preview(fn () => $service->updateTimeSlot($slot, $data + $this->consent($first)));
        $this->assertNotSame($first['token'], $next['token']);
        $this->assertCount(2, $next['reservations']);
        $this->assertSame('10:00', substr($slot->fresh()->start_time, 0, 5));
        $this->assertSame(0, FinancialAuditLog::count());
    }

    public function test_capacity_overflow_rolls_back_all_moves_and_configuration(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $second = $reservation->replicate();
        $second->uuid = (string) str()->uuid();
        $second->save();
        $service = app(FacilityConfigurationService::class);
        $data = ['start_time' => '11:00', 'end_time' => '12:00', 'capacity' => 1];
        $preview = $this->preview(fn () => $service->updateTimeSlot($slot, $data));
        $this->invalid(fn () => $service->updateTimeSlot($slot, $data + $this->consent($preview)));
        $this->assertSame(2, $slot->fresh()->capacity);
        $this->assertSame('10:00', substr($second->fresh()->start_time, 0, 5));
        $this->assertSame(0, FinancialAuditLog::count());
    }

    public function test_blackout_invalid_weekday_and_foreign_slot_cannot_be_forced(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $service = app(FacilityConfigurationService::class);
        $data = ['start_time' => '11:00', 'end_time' => '12:00'];
        $preview = $this->preview(fn () => $service->updateTimeSlot($slot, $data));
        $confirmed = $data + $this->consent($preview);
        $confirmed['reservation_moves'][0]['reservation_date'] = '2026-12-07';
        $this->invalid(fn () => $service->updateTimeSlot($slot, $confirmed));
        $confirmed = $data + $this->consent($preview);
        $confirmed['reservation_moves'][0]['facility_time_slot_id'] = 99999;
        $this->invalid(fn () => $service->updateTimeSlot($slot, $confirmed));
        $facility->facilityBlackouts()->create(['starts_at' => '2026-12-06 11:00:00', 'ends_at' => '2026-12-06 12:00:00']);
        $this->invalid(fn () => $service->updateTimeSlot($slot, $data + $this->consent($preview)));
        $this->assertSame('10:00', substr($reservation->fresh()->start_time, 0, 5));
    }

    public function test_disabled_days_and_slots_do_not_reopen_manual_booking(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $reservation->update(['status' => 'cancelled']);
        $service = app(FacilityConfigurationService::class);
        $service->updateTimeSlot($slot, ['is_active' => false]);
        $this->assertFalse(app(FacilityAvailabilityService::class)->forDate($facility->fresh(), '2026-12-06')['manual_allowed']);
        $create = fn () => app(FacilityReservationService::class)->create(['building_facility_id' => $facility->id,
            'unit_id' => $reservation->unit_id, 'user_id' => $reservation->user_id,
            'reservation_date' => '2026-12-06', 'start_time' => '10:00', 'end_time' => '11:00']);
        $this->invalid($create);
        $service->updateSchedule($schedule, ['is_active' => false]);
        $this->assertFalse(app(FacilityAvailabilityService::class)->forDate($facility->fresh(), '2026-12-06')['manual_allowed']);
        $this->invalid($create);
    }

    public function test_shortening_window_disables_outside_slots_and_manual_reservations_need_destination(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $reservation->update(['facility_time_slot_id' => null]);
        $service = app(FacilityConfigurationService::class);
        $preview = $this->preview(fn () => $service->updateSchedule($schedule, ['end_time' => '10:30']));
        $this->assertCount(1, $preview['reservations']);
        $this->assertEmpty($preview['slots']);
        $this->assertTrue($slot->fresh()->is_active);
        $reservation->update(['status' => 'cancelled']);
        $service->updateSchedule($schedule, ['end_time' => '10:30']);
        $this->assertFalse($slot->fresh()->is_active);
    }

    public function test_manager_move_respects_daily_quota_and_new_configuration_invalidates_consent(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $facility->facilityReservationRules()->create(['max_reservation_per_unit' => 1]);
        $nextSchedule = $facility->facilitySchedules()->create(['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '14:00', 'is_active' => true]);
        $nextSlot = $nextSchedule->facilityTimeSlots()->create(['start_time' => '12:00', 'end_time' => '13:00', 'capacity' => 3, 'is_active' => true]);
        $second = $reservation->replicate();
        $second->uuid = (string) str()->uuid();
        $second->reservation_date = '2026-12-07';
        $second->start_time = '09:00';
        $second->end_time = '10:00';
        $second->facility_time_slot_id = null;
        $second->save();
        $service = app(FacilityConfigurationService::class);
        $preview = $this->preview(fn () => $service->updateSchedule($schedule, ['is_active' => false]));
        $data = ['is_active' => false] + $this->consent($preview);
        $data['reservation_moves'][0] = ['id' => $reservation->id, 'facility_time_slot_id' => $nextSlot->id, 'reservation_date' => '2026-12-07'];
        $this->invalid(fn () => $service->updateSchedule($schedule, $data));
        $this->assertTrue($schedule->fresh()->is_active);
        $nextSlot->update(['capacity' => 4]);
        $renewed = $this->preview(fn () => $service->updateSchedule($schedule, $data));
        $this->assertNotSame($preview['token'], $renewed['token']);
    }

    public function test_already_started_reservation_and_price_only_edits_do_not_move_bookings(): void
    {
        [$facility, $schedule, $slot, $reservation] = $this->scenario();
        $service = app(FacilityConfigurationService::class);
        $service->updateTimeSlot($slot, ['price' => 5000]);
        $this->assertSame(900, $reservation->fresh()->price);
        $this->travelTo(CarbonImmutable::parse('2026-12-06 10:30:00', $facility->building->timezone ?: config('app.timezone')));
        $service->updateTimeSlot($slot, ['start_time' => '12:00', 'end_time' => '13:00']);
        $this->assertSame('10:00', substr($reservation->fresh()->start_time, 0, 5));
    }
}
