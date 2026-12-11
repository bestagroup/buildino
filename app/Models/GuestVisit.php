<?php

namespace App\Models;

use App\Enums\GuestVisitStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GuestVisit extends Model
{
    use HasFactory, \App\Models\Concerns\LocksElapsedRecords;

    public function hasElapsed(): bool
    {
        if ($this->getRawOriginal('auto_expired_at') !== null) return true;
        if ($this->getRawOriginal('status') === \App\Enums\GuestVisitStatus::Entered->value) {
            return $this->presenceDeadline()?->lte(now()) ?? false;
        }
        return $this->effectiveExpiresAt()?->lte(now()) ?? false;
    }

    public function effectiveExpiresAt(): ?\Carbon\CarbonImmutable
    {
        $end = $this->getRawOriginal('expected_exit_at');
        if ($end !== null) {
            return \Carbon\CarbonImmutable::parse($end, config('app.timezone'));
        }

        $created = $this->getRawOriginal('created_at');
        return $created === null ? null : \Carbon\CarbonImmutable::parse($created, config('app.timezone'))->addDays(3);
    }

    public function presenceDeadline(): ?\Carbon\CarbonImmutable
    {
        $entry = $this->guestAccessLogs()->where('action', 'entry')->max('occurred_at');
        return $entry ? \Carbon\CarbonImmutable::parse($entry, config('app.timezone'))->addDays(10) : null;
    }

    protected $table = 'guest_visits';

    protected $fillable = [
        'auto_expired_at',
        'guest_id',
        'unit_id',
        'registered_by',
        'expected_entry_at',
        'expected_exit_at',
        'status',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'auto_expired_at' => 'datetime',
            'expected_entry_at' => 'datetime',
            'expected_exit_at' => 'datetime',
            'status' => GuestVisitStatus::class,
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(
            Guest::class,
            'guest_id'
        );
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(
            Unit::class,
            'unit_id'
        );
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'registered_by'
        );
    }

    public function guestAccessLogs(): HasMany
    {
        return $this->hasMany(
            GuestAccessLog::class,
            'guest_visit_id'
        );
    }
}
