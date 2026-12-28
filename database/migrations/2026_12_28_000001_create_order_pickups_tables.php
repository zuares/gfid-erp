<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_pickups', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('carrier_name', 120);
            $table->string('handoff_mode', 30);
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handed_over_at')->nullable();
            $table->foreignId('handed_over_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('receiver_name', 120)->nullable();
            $table->unsignedInteger('received_count')->nullable();
            $table->text('handover_note')->nullable();
            $table->string('proof_path')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['employee_id', 'created_at']);
        });

        Schema::create('order_pickup_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_pickup_id')->constrained('order_pickups')->restrictOnDelete();
            $table->foreignId('shipment_order_scan_id')->nullable()->constrained('shipment_order_scans')->nullOnDelete();
            $table->string('package_code', 200)->unique();
            $table->string('order_no', 200);
            $table->string('shipment_code', 100);
            $table->string('store_name', 150)->nullable();
            $table->string('marketplace_status', 40)->nullable();
            $table->string('status', 20)->default('ready');
            $table->string('exception_reason', 250)->nullable();
            $table->timestamp('scanned_at');
            $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['order_pickup_id', 'status']);
            $table->index('order_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_pickup_packages');
        Schema::dropIfExists('order_pickups');
    }
};
