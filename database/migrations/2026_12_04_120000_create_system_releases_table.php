<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('system_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 50)->unique();
            $table->text('changes');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            // A database constraint survives optimize:clear and coordinates all servers.
            $table->string('active_key')->nullable()->unique();
            $table->json('steps');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('system_releases');
    }
};
