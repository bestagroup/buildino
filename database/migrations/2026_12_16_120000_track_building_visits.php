<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->timestamp('last_visited_at')->nullable());
        // Before tracking began, absence of per-building visits cannot be proven.
        DB::table('buildings')->whereNull('last_visited_at')->update(['last_visited_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->dropColumn('last_visited_at'));
    }
};
