<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exercises', function (Blueprint $table): void {
            $table->unique(['center_id', 'course_final_exam_course_id', 'id'], 'exercises_center_course_exam_identity_unique');
            $table->unsignedBigInteger('draft_final_exam_revision_id')->nullable();
            $table->unsignedBigInteger('published_final_exam_revision_id')->nullable();
        });

        Schema::create('course_final_exam_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('exercise_id');
            $table->unsignedInteger('version_number');
            $table->string('status', 20)->default('draft');
            $table->string('title', 255);
            $table->text('instructions')->nullable();
            $table->decimal('passing_score', 5, 2)->default(70);
            $table->unsignedInteger('max_attempts')->nullable();
            $table->json('result_settings');
            $table->decimal('total_points', 10, 2)->default(0);
            $table->json('questions_snapshot');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'course_id', 'exercise_id', 'id'], 'cfer_course_exercise_revision_identity_unique');
            $table->unique(['center_id', 'exercise_id', 'id'], 'cfer_exercise_revision_identity_unique');
            $table->unique(['center_id', 'course_id', 'id'], 'cfer_course_revision_identity_unique');
            $table->unique(['center_id', 'exercise_id', 'version_number'], 'cfer_version_unique');
            $table->foreign(['center_id', 'course_id', 'exercise_id'], 'cfer_exercise_fk')
                ->references(['center_id', 'course_final_exam_course_id', 'id'])->on('exercises')->restrictOnDelete();
        });

        Schema::table('exercises', function (Blueprint $table): void {
            $table->foreign(['center_id', 'course_final_exam_course_id', 'id', 'draft_final_exam_revision_id'], 'exercises_draft_final_exam_revision_fk')
                ->references(['center_id', 'course_id', 'exercise_id', 'id'])->on('course_final_exam_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'course_final_exam_course_id', 'id', 'published_final_exam_revision_id'], 'exercises_published_final_exam_revision_fk')
                ->references(['center_id', 'course_id', 'exercise_id', 'id'])->on('course_final_exam_revisions')->restrictOnDelete();
        });

        Schema::table('questions', function (Blueprint $table): void {
            $table->unsignedBigInteger('course_final_exam_revision_id')->nullable()->after('exercise_id');
        });
        Schema::table('questions', function (Blueprint $table): void {
            $table->foreign(['center_id', 'exercise_id', 'course_final_exam_revision_id'], 'questions_course_final_exam_revision_fk')
                ->references(['center_id', 'exercise_id', 'id'])->on('course_final_exam_revisions')->restrictOnDelete();
        });

        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->unsignedBigInteger('course_final_exam_revision_id')->nullable()->after('exercise_id');
        });
        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->foreign(['center_id', 'exercise_id', 'course_final_exam_revision_id'], 'exercise_attempts_course_final_exam_revision_fk')
                ->references(['center_id', 'exercise_id', 'id'])->on('course_final_exam_revisions')->restrictOnDelete();
            $table->index(['center_id', 'student_profile_id', 'course_final_exam_revision_id', 'status'], 'exercise_attempts_final_exam_revision_status_index');
        });

        Schema::table('certificates', function (Blueprint $table): void {
            $table->dropUnique('certificates_course_student_unique');
            $table->unsignedBigInteger('course_final_exam_revision_id')->nullable()->after('final_exam_attempt_id');
            $table->unsignedBigInteger('supersedes_certificate_id')->nullable()->after('status');
            $table->index(['center_id', 'course_id', 'student_profile_id', 'status'], 'certificates_student_status_index');
        });
        Schema::table('certificates', function (Blueprint $table): void {
            $table->unique(['center_id', 'course_id', 'student_profile_id', 'id'], 'certificates_student_identity_unique');
            $table->foreign(['center_id', 'course_id', 'course_final_exam_revision_id'], 'certificates_final_exam_revision_fk')
                ->references(['center_id', 'course_id', 'id'])->on('course_final_exam_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'course_id', 'student_profile_id', 'supersedes_certificate_id'], 'certificates_supersedes_fk')
                ->references(['center_id', 'course_id', 'student_profile_id', 'id'])->on('certificates')->restrictOnDelete();
        });

        $exams = DB::table('exercises')->where('assessment_type', 'course_final_exam')->orderBy('id')->get();
        foreach ($exams as $exam) {
            $questions = DB::table('questions')->where('center_id', $exam->center_id)->where('exercise_id', $exam->id)
                ->orderBy('sort_order')->orderBy('id')->get();
            $snapshot = [];
            $totalPoints = 0;
            foreach ($questions as $question) {
                $options = DB::table('question_options')->where('center_id', $exam->center_id)->where('question_id', $question->id)
                    ->orderBy('sort_order')->orderBy('id')->get()->map(fn ($option): array => [
                        'id' => (int) $option->id,
                        'option_text' => $option->option_text,
                        'is_correct' => (bool) $option->is_correct,
                        'sort_order' => (int) $option->sort_order,
                    ])->all();
                $snapshot[] = [
                    'id' => (int) $question->id,
                    'question_type' => $question->question_type,
                    'prompt' => $question->prompt,
                    'answer_config' => $question->answer_config === null ? null : json_decode($question->answer_config, true),
                    'explanation' => $question->explanation,
                    'points' => (float) $question->points,
                    'sort_order' => (int) $question->sort_order,
                    'options' => $options,
                ];
                $totalPoints += (float) $question->points;
            }
            $published = $exam->status === 'published' && $exam->published_at !== null;
            $revisionId = DB::table('course_final_exam_revisions')->insertGetId([
                'center_id' => $exam->center_id,
                'course_id' => $exam->course_final_exam_course_id,
                'exercise_id' => $exam->id,
                'version_number' => 1,
                'status' => $published ? 'published' : 'draft',
                'title' => $exam->title,
                'instructions' => $exam->instructions,
                'passing_score' => $exam->passing_score,
                'max_attempts' => $exam->max_attempts,
                'result_settings' => $exam->result_settings ?? json_encode([]),
                'total_points' => $totalPoints,
                'questions_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'published_at' => $published ? $exam->published_at : null,
                'created_at' => $exam->created_at,
                'updated_at' => $exam->updated_at,
            ]);
            DB::table('questions')->where('center_id', $exam->center_id)->where('exercise_id', $exam->id)
                ->update(['course_final_exam_revision_id' => $revisionId]);
            DB::table('exercises')->where('id', $exam->id)->update([
                'draft_final_exam_revision_id' => $published ? null : $revisionId,
                'published_final_exam_revision_id' => $published ? $revisionId : null,
            ]);
            DB::table('exercise_attempts')->where('center_id', $exam->center_id)->where('exercise_id', $exam->id)
                ->update(['course_final_exam_revision_id' => $revisionId]);
        }

        DB::table('certificates')->whereNull('course_final_exam_revision_id')->orderBy('id')->each(function ($certificate): void {
            $revisionId = DB::table('exercise_attempts')->where('id', $certificate->final_exam_attempt_id)->value('course_final_exam_revision_id');
            if ($revisionId) {
                DB::table('certificates')->where('id', $certificate->id)->update(['course_final_exam_revision_id' => $revisionId]);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('course_final_exam_revisions')->exists()) {
            throw new RuntimeException('Course final exam revision history must be backed up before rolling back.');
        }

        Schema::table('certificates', function (Blueprint $table): void {
            $table->dropForeign('certificates_final_exam_revision_fk');
            $table->dropForeign('certificates_supersedes_fk');
            $table->dropUnique('certificates_student_identity_unique');
            $table->dropIndex('certificates_student_status_index');
            $table->dropColumn(['course_final_exam_revision_id', 'supersedes_certificate_id']);
            $table->unique(['center_id', 'course_id', 'student_profile_id'], 'certificates_course_student_unique');
        });
        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->dropForeign('exercise_attempts_course_final_exam_revision_fk');
            $table->dropIndex('exercise_attempts_final_exam_revision_status_index');
            $table->dropColumn('course_final_exam_revision_id');
        });
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropForeign('questions_course_final_exam_revision_fk');
            $table->dropColumn('course_final_exam_revision_id');
        });
        Schema::table('exercises', function (Blueprint $table): void {
            $table->dropForeign('exercises_draft_final_exam_revision_fk');
            $table->dropForeign('exercises_published_final_exam_revision_fk');
            $table->dropUnique('exercises_center_course_exam_identity_unique');
            $table->dropColumn(['draft_final_exam_revision_id', 'published_final_exam_revision_id']);
        });
        Schema::dropIfExists('course_final_exam_revisions');
    }
};
