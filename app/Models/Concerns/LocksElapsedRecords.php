<?php

namespace App\Models\Concerns;

use Illuminate\Validation\ValidationException;

trait LocksElapsedRecords
{
    protected static function bootLocksElapsedRecords(): void
    {
        static::updating(function ($record): void {
            // Lifecycle housekeeping may archive a record, but never rewrite history.
            if (array_keys($record->getDirty()) === ['status'] && in_array($record->getAttributes()['status'], ['expired', 'completed'], true)) {
                return;
            }
            $record->assertTimeIsOpen();
        });
        static::deleting(fn ($record) => $record->assertTimeIsOpen());
    }

    public function assertTimeIsOpen(): void
    {
        if ($this->hasElapsed()) {
            throw ValidationException::withMessages(['record' => ['زمان این رکورد پایان یافته است؛ تغییر، حذف یا انجام عملیات جدید مجاز نیست.']]);
        }
    }
}
