<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Total storage capacity in litres per fuel; null = not set or no such tank.
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->decimal('tank_ms', 10, 2)->nullable();
            $table->decimal('tank_hsd', 10, 2)->nullable();
            $table->decimal('tank_speed', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->dropColumn(['tank_ms', 'tank_hsd', 'tank_speed']);
        });
    }
};
