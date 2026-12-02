<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Starter options for the dropdowns in the admin tyre form (Season, Tyre
     * Type, Fuel Efficiency, Speed Rating). Each list is only filled when it is
     * completely empty, so anything already set up in Admin → Attributes is
     * left exactly as it is.
     */
    public function up(): void
    {
        $now = now();
        $row = fn (array $values) => $values + ['status' => 'active', 'created_at' => $now, 'updated_at' => $now];

        $this->fillIfEmpty('seasons', array_map(
            fn ($name) => $row(['name' => $name]),
            ['Summer', 'Winter', 'All Season'],
        ));

        $this->fillIfEmpty('tyre_types', array_map(
            fn ($name) => $row(['name' => $name]),
            ['Car', 'Van', '4x4 / SUV'],
        ));

        // Current EU tyre label fuel efficiency classes
        $this->fillIfEmpty('fuel_efficiencies', array_map(
            fn ($rating) => $row(['rating' => $rating]),
            ['A', 'B', 'C', 'D', 'E'],
        ));

        // Common speed ratings with their maximum speed in km/h
        $this->fillIfEmpty('speed_ratings', array_map(
            fn ($rating, $max) => $row(['rating' => $rating, 'max_speed' => $max]),
            ['Q', 'R', 'S', 'T', 'H', 'V', 'W', 'Y'],
            [160, 170, 180, 190, 210, 240, 270, 300],
        ));
    }

    /** Starter options are left in place (they may now be used by tyres). */
    public function down(): void
    {
    }

    /** @param list<array<string, mixed>> $rows */
    private function fillIfEmpty(string $table, array $rows): void
    {
        if (Schema::hasTable($table) && DB::table($table)->count() === 0) {
            DB::table($table)->insert($rows);
        }
    }
};
