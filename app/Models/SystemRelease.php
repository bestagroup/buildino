<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class SystemRelease extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'completed_at' => 'datetime'];
    }

    public static function displayedVersion(): string
    {
        return once(fn () => Schema::hasTable('system_releases')
            ? (static::where('status', 'succeeded')->latest('id')->value('version') ?? '1.0') : '1.0');
    }
}
