<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extra tyre details shown in the tyre listing and used as filters:
     * EU label wet grip class and external noise, load index and run-flat.
     */
    public function up(): void
    {
        Schema::table('tyres', function (Blueprint $table) {
            if (! Schema::hasColumn('tyres', 'wet_grip')) {
                $table->string('wet_grip', 1)->nullable()->after('fuel_efficiency_id');
            }
            if (! Schema::hasColumn('tyres', 'noise_db')) {
                $table->unsignedTinyInteger('noise_db')->nullable()->after('wet_grip');
            }
            if (! Schema::hasColumn('tyres', 'load_index')) {
                $table->string('load_index', 10)->nullable()->after('speed_rating_id');
            }
            if (! Schema::hasColumn('tyres', 'run_flat')) {
                $table->boolean('run_flat')->default(false)->after('load_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tyres', function (Blueprint $table) {
            foreach (['wet_grip', 'noise_db', 'load_index', 'run_flat'] as $column) {
                if (Schema::hasColumn('tyres', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
