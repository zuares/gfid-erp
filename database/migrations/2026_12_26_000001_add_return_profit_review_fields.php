<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table): void {
            $table->string('return_remainder_outcome', 20)->nullable();
            $table->timestamp('return_remainder_reviewed_at')->nullable();
            $table->unsignedBigInteger('return_remainder_reviewed_by')->nullable();
        });
        Schema::table('shipment_return_lines', function (Blueprint $table): void {
            $table->string('profit_disposition', 20)->default('pending');
            $table->decimal('recoverable_unit_cost', 18, 4)->nullable();
            $table->timestamp('profit_reviewed_at')->nullable();
            $table->unsignedBigInteger('profit_reviewed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table): void {
            $table->dropColumn(['return_remainder_outcome', 'return_remainder_reviewed_at', 'return_remainder_reviewed_by']);
        });
        Schema::table('shipment_return_lines', function (Blueprint $table): void {
            $table->dropColumn(['profit_disposition', 'recoverable_unit_cost', 'profit_reviewed_at', 'profit_reviewed_by']);
        });
    }
};
