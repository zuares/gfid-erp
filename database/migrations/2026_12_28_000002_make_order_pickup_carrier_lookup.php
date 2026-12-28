<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_pickups', function (Blueprint $table) {
            $table->string('carrier_name', 120)->nullable()->change();
        });

        Schema::table('order_pickup_packages', function (Blueprint $table) {
            $table->string('carrier_name', 120)->nullable()->after('store_name');
        });
    }

    public function down(): void
    {
        Schema::table('order_pickup_packages', function (Blueprint $table) {
            $table->dropColumn('carrier_name');
        });

        DB::table('order_pickups')->whereNull('carrier_name')->update(['carrier_name' => 'Belum ditentukan']);
        Schema::table('order_pickups', function (Blueprint $table) {
            $table->string('carrier_name', 120)->nullable(false)->change();
        });
    }
};
