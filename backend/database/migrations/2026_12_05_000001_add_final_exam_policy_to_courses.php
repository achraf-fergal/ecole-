<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->string('final_exam_policy', 20)
                ->default('none')
                ->after('progression_mode');
        });

        // Preserve existing behavior for courses that already have a final exam configured.
        DB::table('courses')
            ->whereIn('id', function ($query): void {
                $query->select('course_final_exam_course_id')
                    ->from('exercises')
                    ->where('assessment_type', 'course_final_exam')
                    ->whereNotNull('course_final_exam_course_id');
            })
            ->update(['final_exam_policy' => 'required']);

        // Allow certificates issued on course completion (when final exam is none/optional).
        Schema::table('certificates', function (Blueprint $table): void {
            $table->unsignedBigInteger('final_exam_attempt_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('certificates')->whereNull('final_exam_attempt_id')->exists()) {
            throw new RuntimeException('Completion certificates without a final exam attempt must be removed before rolling back.');
        }

        Schema::table('certificates', function (Blueprint $table): void {
            $table->unsignedBigInteger('final_exam_attempt_id')->nullable(false)->change();
        });

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn('final_exam_policy');
        });
    }
};
