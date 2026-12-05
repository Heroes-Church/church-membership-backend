<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration 
{
    public function up(): void
    {
        Schema::create('membership_final_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('church_id')->constrained();
            $table->foreignId('enrollment_id')->unique()->constrained('membership_process_enrollments');
            $table->enum('decision', ['approved','declined']);
            $table->foreignId('decided_by')->constrained('users');
            $table->dateTime('decided_at');
            $table->index(['church_id','decision','decided_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_final_decisions');
    }
};
