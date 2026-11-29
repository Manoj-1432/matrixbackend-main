<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Free battery check offered at checkout:
     * - orders.battery_check: whether the customer asked for it
     * - setting battery_check_enabled: on/off switch in Admin → Settings (starts on)
     */
    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'battery_check')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->boolean('battery_check')->default(false);
            });
        }

        if (Schema::hasTable('settings') && ! DB::table('settings')->where('key', 'battery_check_enabled')->exists()) {
            DB::table('settings')->insert([
                'key' => 'battery_check_enabled',
                'value' => '1',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'battery_check')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('battery_check');
            });
        }
        DB::table('settings')->where('key', 'battery_check_enabled')->delete();
    }
};
