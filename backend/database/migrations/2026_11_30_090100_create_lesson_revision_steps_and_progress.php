<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! $this->hasIndex('lesson_blocks', 'lesson_blocks_revision_identity_unique')) {
            Schema::table('lesson_blocks', function (Blueprint $table): void {
                $table->unique(
                    ['center_id', 'lesson_id', 'lesson_revision_id', 'id'],
                    'lesson_blocks_revision_identity_unique'
                );
            });
        }

        if (! Schema::hasTable('lesson_revision_steps')) Schema::create('lesson_revision_steps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('lesson_id');
            $table->unsignedBigInteger('lesson_revision_id');
            $table->unsignedBigInteger('lesson_block_id');
            $table->string('step_type', 20);
            $table->unsignedInteger('node_index')->nullable();
            $table->unsignedInteger('sort_order');
            $table->boolean('is_required')->default(true);
            $table->timestamps();

            $table->unique(['center_id', 'lesson_revision_id', 'sort_order'], 'lesson_revision_steps_revision_order_unique');
            $table->unique(['center_id', 'lesson_id', 'lesson_revision_id', 'id'], 'lesson_revision_steps_identity_unique');
            $table->index(['center_id', 'course_id', 'lesson_id'], 'lesson_revision_steps_course_lesson_index');
            $table->foreign(['center_id', 'course_id'], 'lrs_course_fk')->references(['center_id', 'id'])->on('courses')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_id'], 'lrs_lesson_fk')->references(['center_id', 'id'])->on('lessons')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_id', 'lesson_revision_id'], 'lrs_revision_fk')->references(['center_id', 'lesson_id', 'id'])->on('lesson_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_id', 'lesson_revision_id', 'lesson_block_id'], 'lrs_block_fk')->references(['center_id', 'lesson_id', 'lesson_revision_id', 'id'])->on('lesson_blocks')->restrictOnDelete();
        });

        // MySQL DDL is not transactional. If an earlier run stopped after creating
        // this table, add the remaining relations without recreating its indexes.
        if (Schema::hasTable('lesson_revision_steps')) {
            if (! $this->hasForeignKey('lesson_revision_steps', ['center_id', 'lesson_id', 'lesson_revision_id'])) {
                Schema::table('lesson_revision_steps', function (Blueprint $table): void {
                    $table->foreign(['center_id', 'lesson_id', 'lesson_revision_id'], 'lrs_revision_fk')->references(['center_id', 'lesson_id', 'id'])->on('lesson_revisions')->restrictOnDelete();
                });
            }
            if (! $this->hasForeignKey('lesson_revision_steps', ['center_id', 'lesson_id', 'lesson_revision_id', 'lesson_block_id'])) {
                Schema::table('lesson_revision_steps', function (Blueprint $table): void {
                    $table->foreign(['center_id', 'lesson_id', 'lesson_revision_id', 'lesson_block_id'], 'lrs_block_fk')->references(['center_id', 'lesson_id', 'lesson_revision_id', 'id'])->on('lesson_blocks')->restrictOnDelete();
                });
            }
        }

        if (! Schema::hasTable('lesson_step_progresses')) Schema::create('lesson_step_progresses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedBigInteger('lesson_id');
            $table->unsignedBigInteger('lesson_revision_id');
            $table->unsignedBigInteger('lesson_revision_step_id');
            $table->string('status', 20)->default('in_progress');
            $table->string('completion_source', 30)->nullable();
            $table->unsignedBigInteger('exercise_attempt_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_accessed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'student_profile_id', 'lesson_revision_step_id'], 'lesson_step_progresses_student_step_unique');
            $table->index(['center_id', 'student_profile_id', 'lesson_id'], 'lesson_step_progresses_student_lesson_index');
            $table->foreign(['center_id', 'student_profile_id'], 'lsp_student_fk')->references(['center_id', 'id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_id'], 'lsp_lesson_fk')->references(['center_id', 'id'])->on('lessons')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_id', 'lesson_revision_id', 'lesson_revision_step_id'], 'lsp_step_fk')->references(['center_id', 'lesson_id', 'lesson_revision_id', 'id'])->on('lesson_revision_steps')->restrictOnDelete();
            $table->foreign('exercise_attempt_id', 'lsp_attempt_fk')->references('id')->on('exercise_attempts')->nullOnDelete();
        });

        // Snapshot already published content without altering the source revisions.
        DB::table('lesson_revisions as revisions')
            ->join('lessons', function ($join): void {
                $join->on('lessons.id', '=', 'revisions.lesson_id')
                    ->on('lessons.center_id', '=', 'revisions.center_id');
            })
            ->join('course_modules', function ($join): void {
                $join->on('course_modules.id', '=', 'lessons.course_module_id')
                    ->on('course_modules.center_id', '=', 'lessons.center_id');
            })
            ->where('revisions.status', 'published')
            ->select(['revisions.id as revision_id', 'revisions.center_id', 'revisions.lesson_id', 'course_modules.course_id'])
            ->orderBy('revisions.id')
            ->chunk(100, function ($revisions): void {
                foreach ($revisions as $revision) {
                    $blocks = DB::table('lesson_blocks')
                        ->where('center_id', $revision->center_id)
                        ->where('lesson_id', $revision->lesson_id)
                        ->where('lesson_revision_id', $revision->revision_id)
                        ->orderBy('sort_order')->orderBy('id')->get();
                    $stepOrder = 0;
                    foreach ($blocks as $block) {
                        $nodeCount = 1;
                        if ($block->block_type === 'text') {
                            $document = is_string($block->content_json) ? json_decode($block->content_json, true) : (array) $block->content_json;
                            $content = is_array($document) && is_array($document['content'] ?? null) ? $document['content'] : [];
                            $nodeCount = max(1, count($content));
                        }
                        for ($nodeIndex = 0; $nodeIndex < $nodeCount; $nodeIndex++) {
                            DB::table('lesson_revision_steps')->insertOrIgnore([
                                'center_id' => $revision->center_id,
                                'course_id' => $revision->course_id,
                                'lesson_id' => $revision->lesson_id,
                                'lesson_revision_id' => $revision->revision_id,
                                'lesson_block_id' => $block->id,
                                'step_type' => $block->block_type,
                                'node_index' => $block->block_type === 'text' ? $nodeIndex : null,
                                'sort_order' => $stepOrder++,
                                'is_required' => true,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_step_progresses');
        Schema::dropIfExists('lesson_revision_steps');
        Schema::table('lesson_blocks', function (Blueprint $table): void {
            $table->dropUnique('lesson_blocks_revision_identity_unique');
        });
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index): bool => ($index['name'] ?? null) === $name);
    }

    private function hasForeignKey(string $table, array $columns): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(fn (array $foreign): bool => ($foreign['columns'] ?? []) === $columns);
    }
};
