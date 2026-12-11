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
            $data = $this->validateSchedule($data);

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
            $data = $this->validateSchedule($data, $visit);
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
    private function validateSchedule(array $data, ?GuestVisit $visit = null): array
    {
        $timing = array_replace([
            'expected_entry_at' => $visit?->expected_entry_at,
            'expected_exit_at' => $visit?->expected_exit_at,
        ], array_intersect_key($data, array_flip(['expected_entry_at', 'expected_exit_at'])));

        // Legacy visits without a deadline remain unchanged until explicitly scheduled.
        $requiresDeadline = $visit === null || $visit->expected_exit_at !== null
            || array_key_exists('expected_exit_at', $data);
        Validator::make($timing, [
            'expected_entry_at' => ['nullable', 'date'],
            'expected_exit_at' => [$requiresDeadline ? 'required' : 'nullable', 'date'],
        ])->validate();

        $entry = $timing['expected_entry_at'] ? CarbonImmutable::parse($timing['expected_entry_at']) : null;
        $exit = $timing['expected_exit_at'] ? CarbonImmutable::parse($timing['expected_exit_at']) : null;
        if ($exit && ($exit->lessThanOrEqualTo(now()) || ($entry && $exit->lessThanOrEqualTo($entry)))) {
            throw ValidationException::withMessages([
                'expected_exit_at' => ['پایان اعتبار باید بعد از زمان ورود و زمان فعلی باشد.'],
            ]);
        }

        foreach (['expected_entry_at' => $entry, 'expected_exit_at' => $exit] as $key => $date) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $date?->setTimezone(config('app.timezone'))->toDateTimeString();
            }
        }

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
