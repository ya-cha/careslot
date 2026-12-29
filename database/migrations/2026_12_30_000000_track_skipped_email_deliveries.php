<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_deliveries', function (Blueprint $table) {
            if (! Schema::hasColumn('email_deliveries', 'skipped_at')) {
                $table->timestamp('skipped_at')->nullable();
            }
            $table->string('skip_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('email_deliveries', function (Blueprint $table) {
            $table->dropColumn(['skipped_at', 'skip_reason']);
        });
    }
};
