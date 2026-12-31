<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_teachers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('teacher_user_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'course_id', 'teacher_user_id'], 'course_teachers_assignment_unique');
            $table->foreign(['center_id', 'course_id'], 'course_teachers_course_fk')
                ->references(['center_id', 'id'])->on('courses')->cascadeOnDelete();
            $table->foreign(['center_id', 'teacher_user_id'], 'course_teachers_teacher_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->cascadeOnDelete();
            $table->foreign('assigned_by_user_id', 'course_teachers_assigner_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_teachers');
    }
};
