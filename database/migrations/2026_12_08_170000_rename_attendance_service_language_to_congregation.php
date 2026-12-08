<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->renameColumn('service_language', 'congregation');
        });

        Schema::table('recurring_attendance_schedules', function (Blueprint $table): void {
            $table->renameColumn('service_language', 'congregation');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_attendance_schedules', function (Blueprint $table): void {
            $table->renameColumn('congregation', 'service_language');
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->renameColumn('congregation', 'service_language');
        });
    }
};
