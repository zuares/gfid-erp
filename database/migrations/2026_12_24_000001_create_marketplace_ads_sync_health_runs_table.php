<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_ads_sync_health_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('source', 40);
            $table->date('date_from');
            $table->date('date_to');
            $table->string('status', 20);
            $table->string('error_type', 120)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['store_id', 'source', 'id'], 'ads_health_store_source_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_ads_sync_health_runs');
    }
};
