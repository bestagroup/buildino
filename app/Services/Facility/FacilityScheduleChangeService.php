<?php

namespace App\Services\Facility;

use App\Models\BuildingFacility;
use App\Models\FinancialAuditLog;
use App\Models\User;
use App\Services\FacilityReservationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** Runs inside the configuration transaction, after acquiring the facility lock. */
final class FacilityScheduleChangeService
{
    public function __construct(private readonly FacilityReservationService $reservations) {}

    public function apply(BuildingFacility $facility, string $kind, int $id, array $input, ?User $actor, Closure $update): mixed
    {
        $facility->load('building', 'facilitySchedules.facilityTimeSlots');
        $timezone = $facility->building?->timezone ?: config('app.timezone');
        $now = CarbonImmutable::now($timezone);
        $before = $facility->facilitySchedules->toArray();
        $open = $facility->facilityReservations()->with('unit:id,unit_number', 'user:id,first_name,last_name')
            ->whereIn('status', ['pending', 'payment_pending', 'approved', 'confirmed'])
            ->where('reservation_date', '>=', $now->toDateString())->orderBy('id')->lockForUpdate()->get();
        $revision = [
            $facility->id, $kind, $id, $before,
            Arr::except($input, ['confirmation_token', 'reservation_moves']),
            $open->map(fn ($row) => $row->getAttributes())->all(),
        ];
        $result = $update();
        $facility->load('facilitySchedules.facilityTimeSlots', 'facilityReservationRules', 'facilityBlackouts');
        $oldSchedule = collect($before)->first(fn ($row) => $kind === 'schedule' ? $row['id'] === $id : collect($row['facility_time_slots'])->contains('id', $id));
        $newSchedule = $facility->facilitySchedules->firstWhere('id', $oldSchedule['id']);
        $oldSlots = collect($oldSchedule['facility_time_slots'])->keyBy('id');
        $oldItem = $kind === 'schedule' ? $oldSchedule : $oldSlots[$id];
        $newItem = $kind === 'schedule' ? $newSchedule : $newSchedule->facilityTimeSlots->firstWhere('id', $id);
        $keys = $kind === 'schedule' ? ['day_of_week', 'start_time', 'end_time', 'is_active'] : ['start_time', 'end_time', 'is_active', 'capacity'];
        $changed = collect($keys)->contains(fn ($key) => (string) $oldItem[$key] !== (string) $newItem[$key]);
        if (! $changed) {
            return $result;
        }

        $affected = $open->filter(function ($row) use ($now, $timezone, $oldSchedule, $oldSlots, $oldItem, $kind, $id) {
            if (! CarbonImmutable::parse($row->reservation_date->toDateString().' '.$row->start_time, $timezone)->gt($now)) {
                return false; // Historical and already-started reservations keep their original schedule.
            }
            if ($row->facility_time_slot_id) {
                return $kind === 'slot' ? $row->facility_time_slot_id === $id : $oldSlots->has($row->facility_time_slot_id);
            }

            return $row->reservation_date->dayOfWeek === $oldSchedule['day_of_week']
                && substr($row->start_time, 0, 5) < substr($oldItem['end_time'], 0, 5)
                && substr($row->end_time, 0, 5) > substr($oldItem['start_time'], 0, 5);
        });
        if ($affected->isEmpty()) {
            return $result;
        }

        $token = hash_hmac('sha256', json_encode([$revision, $affected->modelKeys()], JSON_THROW_ON_ERROR), config('app.key'));

        $slots = $facility->facilitySchedules->where('is_active', true)->flatMap(fn ($schedule) => $schedule->facilityTimeSlots->where('is_active', true)->map(fn ($slot) => [
            'id' => $slot->id, 'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($slot->start_time, 0, 5), 'end_time' => substr($slot->end_time, 0, 5),
        ])
        )->keyBy('id');
        $rows = $affected->map(function ($row) use ($slots, $now, $timezone) {
            $target = $slots->get($row->facility_time_slot_id);
            $date = CarbonImmutable::parse($row->reservation_date->toDateString(), $timezone);
            if ($target) {
                // Prefer the same week; never propose moving a reservation into the past.
                $date = $date->addDays($target['day_of_week'] - $date->dayOfWeek);
                if (! $date->setTimeFromTimeString($target['start_time'])->gt($now)) {
                    $date = $date->addWeek();
                }
            }

            return [
                'id' => $row->id, 'unit' => $row->unit?->unit_number,
                'user' => trim(($row->user?->first_name ?? '').' '.($row->user?->last_name ?? '')),
                'old_date' => $row->reservation_date->toDateString(),
                'old_start' => substr($row->start_time, 0, 5), 'old_end' => substr($row->end_time, 0, 5),
                'reservation_date' => $date->toDateString(), 'facility_time_slot_id' => $target['id'] ?? null,
            ];
        })->values();

        if (! hash_equals($token, (string) ($input['confirmation_token'] ?? ''))) {
            throw new HttpResponseException(response()->json([
                'message' => 'رزروهای باز تحت تأثیر تغییر هستند؛ زمان جایگزین را بررسی و تأیید کنید.',
                'code' => 'FACILITY_SCHEDULE_CONFIRMATION_REQUIRED',
                'change' => ['token' => $token, 'reservations' => $rows, 'slots' => $slots->values()],
            ], 409));
        }

        $moves = collect($input['reservation_moves'] ?? []);
        if ($moves->count() !== $affected->count() || $moves->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all() !== $affected->modelKeys()) {
            throw ValidationException::withMessages(['reservation_moves' => ['برای تمام رزروهای نمایش‌داده‌شده، تاریخ و سانس جایگزین مشخص کنید.']]);
        }
        $changes = [];
        foreach ($affected as $reservation) {
            $move = $moves->firstWhere('id', $reservation->id);
            $slot = $slots->get($move['facility_time_slot_id'] ?? null);
            if (! $slot) {
                throw ValidationException::withMessages(['reservation_moves' => ['سانس جایگزین باید فعال و متعلق به همین امکان باشد.']]);
            }
            $old = $reservation->only(['reservation_date', 'facility_time_slot_id', 'start_time', 'end_time']);
            $reservation->update([
                'reservation_date' => $move['reservation_date'], 'facility_time_slot_id' => $slot['id'],
                'start_time' => $slot['start_time'], 'end_time' => $slot['end_time'],
            ]);
            $changes[] = [$reservation, $old];
        }
        // Validate the final state, not intermediate moves (including swaps).
        foreach ($changes as [$reservation, $old]) {
            try {
                $this->reservations->validateRescheduled($facility, $reservation);
            } catch (ValidationException $exception) {
                $index = $moves->search(fn ($move) => (int) $move['id'] === (int) $reservation->id);
                throw ValidationException::withMessages([
                    'reservation_moves.'.$index.'.reservation_date' => Arr::flatten($exception->errors()),
                ]);
            }
            FinancialAuditLog::create([
                'user_id' => $actor?->id, 'action' => 'facility.reservation.rescheduled',
                'entity_type' => $reservation->getMorphClass(), 'entity_id' => $reservation->id,
                'old_values' => $old,
                'new_values' => $reservation->only(['reservation_date', 'facility_time_slot_id', 'start_time', 'end_time']),
                'occurred_at' => now(),
            ]);
        }

        return $result;
    }
}
