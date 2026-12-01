<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funds', function (Blueprint $table) {
            $table->string('system_key', 40)->nullable();
            $table->foreignId('building_bank_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['building_id', 'system_key']);
        });
        Schema::create('fund_cash_documents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('building_id')->constrained()->restrictOnDelete();
            $table->foreignId('fund_id')->constrained()->restrictOnDelete();
            $table->foreignId('building_bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('unit_invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('charge_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('direction', 10);
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->string('document_number', 100);
            $table->text('description')->nullable();
            $table->foreignId('file_id')->nullable()->constrained('files')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['building_id', 'direction', 'document_number'], 'fund_cash_reference_unique');
            $table->index(['fund_id', 'direction']);
        });
        // Historical wallet postings are deliberately not reclassified or replayed.
        DB::table('buildings')->orderBy('id')->chunkById(200, function ($buildings) {
            foreach ($buildings as $building) {
                DB::table('funds')->insertOrIgnore([
                    'building_id' => $building->id, 'system_key' => 'building_cash',
                    'title' => 'صندوق ساختمان', 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Financial documents must not be silently erased during a rollback.
        if (DB::table('fund_cash_documents')->exists()) {
            throw new RuntimeException('Cannot roll back cash fund schema with financial documents.');
        }
        Schema::dropIfExists('fund_cash_documents');
        DB::table('funds')->where('system_key', 'building_cash')->delete();
        Schema::table('funds', function (Blueprint $table) {
            $table->dropForeign(['building_bank_account_id']);
            $table->dropUnique(['building_id', 'system_key']);
            $table->dropColumn(['building_bank_account_id', 'system_key']);
        });
    }
};
