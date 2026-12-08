<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->string('venue', 255)->nullable();
        });

        Schema::table('recurring_attendance_schedules', function (Blueprint $table): void {
            $table->time('service_time')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_attendance_schedules', function (Blueprint $table): void {
            $table->dropColumn('service_time');
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->dropColumn('venue');
        });
    }
};
