<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('weather_sensitivity_source', 24)->default('deterministic');
        });

        // Before provenance was stored, non-unknown values came from the user's manual selection.
        DB::table('tasks')->where('weather_sensitivity', '!=', 'unknown')->update([
            'weather_sensitivity_source' => 'user',
        ]);
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('weather_sensitivity_source');
        });
    }
};
