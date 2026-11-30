<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('church_id')->constrained('churches')->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable();
            $table->string('action', 100);
            $table->string('subject_type', 120);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('changes')->nullable();
            $table->timestamp('occurred_at')->useCurrent();

            $table->foreign(['church_id', 'actor_user_id'], 'audit_logs_church_actor_fk')
                ->references(['church_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
