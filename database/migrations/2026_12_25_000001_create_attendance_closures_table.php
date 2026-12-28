<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Periods with no attendance check: public holidays, the year-end closure,
 * or an open-ended stop (end_date null = until someone resumes it). Set by
 * the Operations Manager and Team Leads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_closures', function (Blueprint $table) {
            $table->id();
            $table->date('start_date');
            // null = open-ended, runs until resumed
            $table->date('end_date')->nullable();
            $table->string('reason', 150);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('resumed_by')->nullable();
            $table->timestamp('resumed_at')->nullable();
            $table->timestamps();
            $table->index(['start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_closures');
    }
};
