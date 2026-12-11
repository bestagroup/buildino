<?php

namespace App\Services;

use App\Enums\GuestAccessAction;
use App\Enums\GuestVisitStatus;
use App\Models\GuestAccessLog;
use App\Models\GuestVisit;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class GuestVisitService
{
    public function __construct(
        private readonly GuestDirectoryService $guests
    ) {
    }

    public function register(
        Unit $unit,
        User $actor,
        array $data
    ): GuestVisit {
        return DB::transaction(function () use (
            $unit,
            $actor,
            $data
        ): GuestVisit {
            $data = $this->validateSchedule($data, null, $unit);

            $guest = $this->guests->resolveForUnit(
                $unit,
                $data['guest']
            );

            $visit = GuestVisit::query()->create([
                'guest_id' => $guest->getKey(),
                'unit_id' => $unit->getKey(),
                'registered_by' => $actor->getKey(),

                'expected_entry_at' => $data['expected_entry_at']
                    ?? null,

                'expected_exit_at' => $data['expected_exit_at']
                    ?? null,

                'status' => GuestVisitStatus::Invited,
                'description' => $data['description']
                    ?? null,
            ]);
            DB::afterCommit(fn () => app(\App\Services\Notifications\GuestArrivalNotice::class)->send($visit));
            return $visit;
        });
    }

    public function update(
        GuestVisit $visit,
        array $data
    ): GuestVisit {
        return DB::transaction(function () use (
            $visit,
            $data
        ): GuestVisit {
            $visit = GuestVisit::query()
                ->lockForUpdate()
                ->findOrFail(
                    $visit->getKey()
                );

            if (
                $visit->status !== GuestVisitStatus::Invited
            ) {
                throw ValidationException::withMessages([
                    'visit' => [
                        'Only an invited visit can be edited.',
                    ],
                ]);
            }

            $visit->assertTimeIsOpen();
            $data = $this->validateSchedule($data, $visit, $visit->unit);
            $visit->update($data);

            return $visit->refresh();
        }, 3);
    }

    public function cancel(
        GuestVisit $visit
    ): GuestVisit {
        return DB::transaction(function () use (
            $visit
        ): GuestVisit {
            $visit = GuestVisit::query()
                ->lockForUpdate()
                ->findOrFail(
                    $visit->getKey()
                );

            if (
                $visit->status === GuestVisitStatus::Cancelled
            ) {
                return $visit;
            }

            if (
                $visit->status !== GuestVisitStatus::Invited
            ) {
                throw ValidationException::withMessages([
                    'visit' => [
                        'Only an invited visit can be cancelled.',
                    ],
                ]);
            }

            $visit->update([
                'status' => GuestVisitStatus::Cancelled,
            ]);

            return $visit->refresh();
        });
    }

    public function recordEntry(
        GuestVisit $visit,
        User $actor,
        array $data
    ): GuestAccessLog {
        $result = DB::transaction(function () use (
            $visit,
            $actor,
            $data
        ): GuestAccessLog|GuestVisit {
            $visit = GuestVisit::query()
                ->with('guest')
                ->lockForUpdate()
                ->findOrFail(
                    $visit->getKey()
                );

            if (
                $visit->status !== GuestVisitStatus::Invited
            ) {
                throw ValidationException::withMessages([
                    'visit' => [
                        'Guest entry is allowed only for an invited visit.',
                    ],
                ]);
            }

            if (
                $visit->hasElapsed()
            ) {
                $visit->update([
                    'status' => GuestVisitStatus::Expired,
                ]);

                /*
                 * Return the expired visit so the state transition commits.
                 * Throwing inside the transaction would roll it back.
                 */
                return $visit->refresh();
            }

            if ($visit->effectiveExpiresAt()?->subDay()->isFuture()) {
                throw ValidationException::withMessages(['visit' => ['تاریخ مراجعه مهمان هنوز فرا نرسیده است.']]);
            }

            $log = $this->createAccessLog(
                $visit,
                $actor,
                GuestAccessAction::Entry,
                $data
            );

            $visit->update([
                'status' => GuestVisitStatus::Entered,
            ]);

            return $log;
        });

        if ($result instanceof GuestVisit) {
            throw ValidationException::withMessages([
                'visit' => [
                    'This guest visit has expired.',
                ],
            ]);
        }

        return $result;
    }

    public function recordExit(
        GuestVisit $visit,
        User $actor,
        array $data
    ): GuestAccessLog {
        return DB::transaction(function () use (
            $visit,
            $actor,
            $data
        ): GuestAccessLog {
            $visit = GuestVisit::query()
                ->with('guest')
                ->lockForUpdate()
                ->findOrFail(
                    $visit->getKey()
                );

            $visit->assertTimeIsOpen();

            if (
                $visit->status !== GuestVisitStatus::Entered
            ) {
                throw ValidationException::withMessages([
                    'visit' => [
                        'Guest exit is allowed only after an entry has been recorded.',
                    ],
                ]);
            }

            $occurredAt = $this->occurredAt(
                $data
            );

            $lastEntry = $visit->guestAccessLogs()
                ->where(
                    'action',
                    GuestAccessAction::Entry->value
                )
                ->latest('occurred_at')
                ->first();

            if (
                $lastEntry
                && $occurredAt->lt(
                    $lastEntry->occurred_at
                )
            ) {
                throw ValidationException::withMessages([
                    'occurred_at' => [
                        'Exit time cannot be before entry time.',
                    ],
                ]);
            }

            if ($visit->effectiveExpiresAt()?->lt($occurredAt)) {
                $data['notes'] = 'خروج با تأخیر. '.($data['notes'] ?? '');
            }
            $data['occurred_at'] = $occurredAt;

            $log = $this->createAccessLog(
                $visit,
                $actor,
                GuestAccessAction::Exit,
                $data
            );

            $visit->update([
                'status' => GuestVisitStatus::Exited,
            ]);

            return $log;
        });
    }

    /** Validate against the locked row, not the potentially stale route model. */
    private function validateSchedule(array $data, ?GuestVisit $visit, Unit $unit): array
    {
        $timezone = $unit->floor->block->building->timezone ?: config('app.timezone');
        $value = $data['expected_entry_at'] ?? $visit?->expected_entry_at;
        Validator::make(['expected_entry_at' => $value], ['expected_entry_at' => ['required', 'date']])->validate();
        $date = CarbonImmutable::parse($value, $timezone)->setTimezone($timezone)->startOfDay();
        if ($date->lt(CarbonImmutable::now($timezone)->startOfDay())) {
            throw ValidationException::withMessages(['expected_entry_at' => ['تاریخ مراجعه نمی‌تواند در گذشته باشد.']]);
        }
        $data['expected_entry_at'] = $date->setTimezone(config('app.timezone'))->toDateTimeString();
        $data['expected_exit_at'] = $date->addDay()->setTimezone(config('app.timezone'))->toDateTimeString();
        return $data;
    }

    private function createAccessLog(
        GuestVisit $visit,
        User $actor,
        GuestAccessAction $action,
        array $data
    ): GuestAccessLog {
        return GuestAccessLog::query()->create([
            'guest_visit_id' => $visit->getKey(),
            'action' => $action,
            'occurred_at' => $this->occurredAt(
                $data
            ),
            'gate' => $data['gate'] ?? null,
            'entry_method' => $data['entry_method'] ?? null,
            'verified_by' => $actor->getKey(),

            'vehicle_plate' => $data['vehicle_plate']
                ?? $visit->guest?->vehicle_plate,

            'notes' => $data['notes'] ?? null,
        ]);
    }

    private function occurredAt(
        array $data
    ): CarbonImmutable {
        return isset($data['occurred_at'])
            ? CarbonImmutable::parse(
                $data['occurred_at']
            )
            : CarbonImmutable::now();
    }
}
