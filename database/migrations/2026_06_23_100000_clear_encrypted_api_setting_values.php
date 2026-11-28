<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('api_settings')) {
            return;
        }

        // Clear any values that were encrypted with a lost APP_KEY so they don't
        // cause DecryptException when read as plain text. Only values that look
        // like Laravel-encrypted payloads (base64 JSON starting "eyJpdiI6") are
        // cleared — plain API keys entered since are never touched.
        DB::table('api_settings')
            ->where('value', 'like', 'eyJpdiI6%')
            ->update(['value' => null]);
    }

    public function down(): void {}
};
