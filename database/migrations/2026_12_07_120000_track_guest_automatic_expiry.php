<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('guest_visits', function (Blueprint $table): void {
            $table->timestamp('auto_expired_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('guest_visits', fn (Blueprint $table) => $table->dropColumn('auto_expired_at'));
    }
};
