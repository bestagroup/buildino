<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('announcement_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('notification_log_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['announcement_id','unit_id','user_id'], 'announcement_unit_recipient_unique');
        });
    }
    public function down(): void { Schema::dropIfExists('announcement_deliveries'); }
};
