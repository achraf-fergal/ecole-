<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('placement_tests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('time_limit_minutes')->default(60);
            $table->string('availability_mode', 20)->default('always');
            $table->date('availability_date')->nullable();
            $table->date('availability_start_date')->nullable();
            $table->date('availability_end_date')->nullable();
            $table->timestamp('availability_starts_at')->nullable();
            $table->unsignedInteger('availability_duration_minutes')->nullable();
        });

        Schema::table('placement_test_revisions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('time_limit_minutes')->default(60);
            $table->string('availability_mode', 20)->default('always');
            $table->date('availability_date')->nullable();
            $table->date('availability_start_date')->nullable();
            $table->date('availability_end_date')->nullable();
            $table->timestamp('availability_starts_at')->nullable();
            $table->unsignedInteger('availability_duration_minutes')->nullable();
        });

        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('time_limit_minutes_snapshot')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->index(
                ['center_id', 'placement_test_assignment_id', 'status', 'deadline_at'],
                'exercise_attempts_placement_deadline_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->dropIndex('exercise_attempts_placement_deadline_index');
            $table->dropColumn(['time_limit_minutes_snapshot', 'deadline_at']);
        });

        Schema::table('placement_test_revisions', function (Blueprint $table): void {
            $table->dropColumn([
                'time_limit_minutes', 'availability_mode', 'availability_date',
                'availability_start_date', 'availability_end_date', 'availability_starts_at',
                'availability_duration_minutes',
            ]);
        });

        Schema::table('placement_tests', function (Blueprint $table): void {
            $table->dropColumn([
                'time_limit_minutes', 'availability_mode', 'availability_date',
                'availability_start_date', 'availability_end_date', 'availability_starts_at',
                'availability_duration_minutes',
            ]);
        });
    }
};
