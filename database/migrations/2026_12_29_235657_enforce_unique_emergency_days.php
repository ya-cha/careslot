<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = ['group_id', 'kita_year_id', 'date'];
        if (DB::table('emergency_days')->select($columns)->groupBy(...$columns)->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Doppelte Betreuungstage je Gruppe und Kita-Jahr vor der Migration fachlich klären.');
        }
        Schema::table('emergency_days', fn (Blueprint $table) => $table->unique($columns, 'unique_group_care_day'));
    }

    public function down(): void
    {
        Schema::table('emergency_days', fn (Blueprint $table) => $table->dropUnique('unique_group_care_day'));
    }
};
