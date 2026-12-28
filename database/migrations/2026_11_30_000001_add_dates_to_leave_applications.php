<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leave can be for chosen days (e.g. the 23rd, 26th and 28th) instead of a
 * whole range. `dates` lists them; start_date/end_date keep the first and
 * last so range queries still find the application. Null = the whole range.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('leave_applications', 'dates')) {
            Schema::table('leave_applications', function (Blueprint $table) {
                $table->json('dates')->nullable()->after('end_date');
            });
        }
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn('dates');
        });
    }
};
