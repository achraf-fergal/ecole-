<?php

namespace Tests\Unit;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LevelTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Fixtures\E2EFixtureManager;
use Tests\TestCase;

class E2EFixtureManagerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test 1: Successful setup creates all required fixture entities and returns expected keys.
     */
    public function test_successful_setup(): void
    {
        $privateDisk = Storage::fake('private');

        $fixture = E2EFixtureManager::setup();

        $this->assertArrayHasKey('centerId', $fixture);
        $this->assertArrayHasKey('centerSlug', $fixture);
        $this->assertArrayHasKey('courseId', $fixture);
        $this->assertArrayHasKey('lessonId', $fixture);
        $this->assertArrayHasKey('assetId', $fixture);
        $this->assertArrayHasKey('imageAssetId', $fixture);
        $this->assertArrayHasKey('imageStorageKey', $fixture);
        $this->assertArrayHasKey('pdfAssetId', $fixture);
        $this->assertArrayHasKey('pdfStorageKey', $fixture);
        $this->assertArrayHasKey('exerciseId', $fixture);
        $this->assertArrayHasKey('adminEmail', $fixture);
        $this->assertArrayHasKey('studentEmail', $fixture);
        $this->assertArrayHasKey('correctOptionId', $fixture);

        $this->assertDatabaseHas('centers', ['id' => $fixture['centerId']]);
        $this->assertDatabaseHas('users', ['id' => $fixture['adminUserId']]);
        $this->assertDatabaseHas('users', ['id' => $fixture['studentUserId']]);
        $this->assertDatabaseHas('courses', ['id' => $fixture['courseId']]);
        $this->assertDatabaseHas('lessons', ['id' => $fixture['lessonId']]);
        $this->assertDatabaseHas('exercises', ['id' => $fixture['exerciseId']]);
        $this->assertDatabaseHas('lesson_assets', ['id' => $fixture['imageAssetId']]);
        $this->assertDatabaseHas('lesson_assets', ['id' => $fixture['pdfAssetId']]);

        // Physical file creation verified
        $privateDisk->assertExists($fixture['imageStorageKey']);
        $privateDisk->assertExists($fixture['pdfStorageKey']);

        // Cleanup
        E2EFixtureManager::teardown($fixture['centerId']);
    }

    /**
     * Test 2: Failed setup actually invokes E2EFixtureManager::setup() with injected failure
     *
     *
     * and rolls back all entities atomically.
     */
    public function test_failed_setup_rollback(): void
    {
        Storage::fake('private');

        $tables = [
            'centers',
            'users',
            'center_user',
            'courses',
            'course_modules',
            'lessons',
            'lesson_assets',
            'exercises',
            'questions',
            'question_options',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }

        $originalDispatcher = Lesson::getEventDispatcher();

        Lesson::setEventDispatcher(
            clone $originalDispatcher
        );

        try {
            Lesson::saving(function (Lesson $lesson): void {
                if (
                    str_starts_with(
                        (string) $lesson->title,
                        'E2E Lesson'
                    )
                ) {
                    throw new \RuntimeException(
                        'Controlled failure during Lesson creation.'
                    );
                }
            });

            try {
                E2EFixtureManager::setup();

                $this->fail(
                    'Expected E2EFixtureManager::setup() to fail.'
                );
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Controlled failure during Lesson creation.',
                    $exception->getMessage()
                );
            }
        } finally {
            Lesson::setEventDispatcher(
                $originalDispatcher
            );
        }

        foreach ($tables as $table) {
            $this->assertSame(
                $before[$table],
                DB::table($table)->count(),
                "Table {$table} must be unchanged after failed fixture setup."
            );
        }

        $this->assertSame(
            [],
            Storage::disk('private')->allFiles('e2e_fixtures/centers')
        );
    }

    /**
     * Test 3: Failed setup removes physical storage files if failure happens after files are created.
     */
    public function test_failed_setup_removes_storage_files_after_late_failure(): void
    {
        Storage::fake('private');

        $tables = [
            'centers',
            'users',
            'center_user',
            'courses',
            'course_modules',
            'lessons',
            'lesson_assets',
            'exercises',
            'questions',
            'question_options',
        ];

        $beforeCounts = [];

        foreach ($tables as $table) {
            $beforeCounts[$table] = DB::table($table)->count();
        }

        $beforeFiles = Storage::disk('private')
            ->allFiles('e2e_fixtures/centers');

        $originalDispatcher = Exercise::getEventDispatcher();

        Exercise::setEventDispatcher(
            clone $originalDispatcher
        );

        try {
            Exercise::creating(function (Exercise $exercise): void {
                if ($exercise->title === 'E2E Assessment Quiz') {
                    throw new \RuntimeException(
                        'Injected failure after storage creation.'
                    );
                }
            });

            try {
                E2EFixtureManager::setup();

                $this->fail(
                    'Expected setup to fail after physical storage creation.'
                );
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Injected failure after storage creation.',
                    $exception->getMessage()
                );
            }
        } finally {
            Exercise::setEventDispatcher(
                $originalDispatcher
            );
        }

        foreach ($tables as $table) {
            $this->assertSame(
                $beforeCounts[$table],
                DB::table($table)->count(),
                "Database table {$table} must roll back completely."
            );
        }

        $afterFiles = Storage::disk('private')
            ->allFiles('e2e_fixtures/centers');

        $this->assertSame(
            $beforeFiles,
            $afterFiles,
            'Failed fixture setup must remove its physical storage files.'
        );
    }

    public function test_setup_generates_pdf_with_correct_xref_offsets(): void
    {
        Storage::fake('private');

        $fixture = E2EFixtureManager::setup();

        try {
            $pdf = Storage::disk('private')->get(
                $fixture['pdfStorageKey']
            );

            $this->assertIsString($pdf);

            $this->assertStringStartsWith(
                "%PDF-1.4\n",
                $pdf
            );

            // Read the XRef offset from startxref.
            $this->assertSame(
                1,
                preg_match(
                    '/startxref\n(\d+)\n%%EOF/s',
                    $pdf,
                    $startxrefMatches
                )
            );

            $xrefOffset = (int) $startxrefMatches[1];

            $this->assertSame(
                'xref',
                substr($pdf, $xrefOffset, 4),
                'startxref must point to the actual XRef section.'
            );

            // Extract all XRef entries.
            $this->assertSame(
                1,
                preg_match(
                    '/xref\n0 4\n(.*?)trailer\n/s',
                    $pdf,
                    $xrefMatches
                )
            );

            $entries = preg_split(
                '/\r\n|\n|\r/',
                trim($xrefMatches[1])
            );

            $this->assertCount(4, $entries);

            // Object 0 must be the free object.
            $this->assertStringContainsString(
                '65535 f',
                $entries[0]
            );

            // Verify that every XRef entry points to its real object.
            for ($objectNumber = 1; $objectNumber <= 3; $objectNumber++) {
                $offset = (int) substr(
                    $entries[$objectNumber],
                    0,
                    10
                );

                $expectedHeader = $objectNumber.' 0 obj';

                $actualHeader = substr(
                    $pdf,
                    $offset,
                    strlen($expectedHeader)
                );

                $this->assertSame(
                    $expectedHeader,
                    $actualHeader,
                    "Incorrect XRef offset for PDF object {$objectNumber}."
                );
            }

            $this->assertGreaterThan(
                100,
                strlen($pdf)
            );
        } finally {
            E2EFixtureManager::teardown(
                $fixture['centerId']
            );
        }
    }

    /**
     * Test 4: Successful teardown deletes all fixture records in foreign-key order and removes storage files.
     */
    public function test_successful_teardown(): void
    {
        $privateDisk = Storage::fake('private');

        $fixture = E2EFixtureManager::setup();
        $centerId = $fixture['centerId'];
        $adminId = $fixture['adminUserId'];
        $studentId = $fixture['studentUserId'];
        $lessonId = $fixture['lessonId'];
        $imageKey = $fixture['imageStorageKey'];
        $pdfKey = $fixture['pdfStorageKey'];

        // The generic fixture intentionally has no published lesson content.
        // Create the minimal revision/block/step needed to exercise the new FK.
        $now = now();
        $revisionId = DB::table('lesson_revisions')->insertGetId([
            'center_id' => $centerId,
            'lesson_id' => $lessonId,
            'version_number' => 1,
            'status' => 'draft',
            'title' => 'E2E teardown revision',
            'description' => null,
            'content_locale' => 'en',
            'duration_minutes' => 1,
            'created_by_user_id' => null,
            'published_by_user_id' => null,
            'published_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('lessons')->where('center_id', $centerId)->where('id', $lessonId)
            ->update(['draft_revision_id' => $revisionId]);
        $blockId = DB::table('lesson_blocks')->insertGetId([
            'center_id' => $centerId,
            'lesson_id' => $lessonId,
            'lesson_revision_id' => $revisionId,
            'block_type' => 'media',
            'sort_order' => 0,
            'content_json' => null,
            'lesson_asset_id' => $fixture['imageAssetId'],
            'exercise_id' => null,
            'settings' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $stepId = DB::table('lesson_revision_steps')->insertGetId([
            'center_id' => $centerId,
            'course_id' => $fixture['courseId'],
            'lesson_id' => $lessonId,
            'lesson_revision_id' => $revisionId,
            'lesson_block_id' => $blockId,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 0,
            'is_required' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('video_playback_sessions')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'center_id' => $centerId,
            'student_profile_id' => $fixture['studentProfileId'],
            'lesson_id' => $lessonId,
            'lesson_revision_id' => $revisionId,
            'lesson_revision_step_id' => $stepId,
            'lesson_asset_id' => $fixture['imageAssetId'],
            'provider' => 'youtube',
            'duration_seconds' => 120,
            'required_watch_seconds' => 60,
            'accumulated_watched_seconds' => 0,
            'last_position_seconds' => 0,
            'watched_ranges' => json_encode([]),
            'last_playback_state' => false,
            'last_heartbeat_at' => now(),
            'expires_at' => now()->addHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        E2EFixtureManager::teardown($centerId);

        $this->assertDatabaseMissing('video_playback_sessions', ['center_id' => $centerId]);

        $this->assertDatabaseMissing('centers', ['id' => $centerId]);
        $this->assertDatabaseMissing('users', ['id' => $adminId]);
        $this->assertDatabaseMissing('users', ['id' => $studentId]);
        $this->assertDatabaseMissing('lessons', ['id' => $lessonId]);
        $this->assertDatabaseMissing('courses', ['id' => $fixture['courseId']]);
        $this->assertDatabaseMissing('lesson_assets', ['id' => $fixture['imageAssetId']]);
        $this->assertDatabaseMissing('lesson_assets', ['id' => $fixture['pdfAssetId']]);

        // Physical storage files deleted during teardown
        $privateDisk->assertMissing($imageKey);
        $privateDisk->assertMissing($pdfKey);
    }

    /**
     * Item Bank rows add restrictive foreign keys to languages, memberships and
     * Questions, while Listening audio paths live inside a private center root.
     * Teardown must remove those records safely and restore immutable-delete guards.
     */
    public function test_teardown_removes_item_bank_records_questions_and_private_audio(): void
    {
        $privateDisk = Storage::fake('private');
        LevelTemplate::query()->firstOrCreate(
            ['code' => 'A1'],
            ['name' => 'A1', 'sort_order' => 1, 'is_active' => true]
        );
        $fixture = E2EFixtureManager::setup();
        $centerId = (int) $fixture['centerId'];
        $now = now();
        $levelTemplateId = (int) LevelTemplate::query()->where('code', 'A1')->value('id');

        $this->assertGreaterThan(0, $levelTemplateId, 'The global A1 CEFR template exists.');

        $entryId = (int) DB::table('placement_item_bank_entries')->insertGetId([
            'center_id' => $centerId,
            'language_id' => (int) $fixture['languageId'],
            'created_by_user_id' => (int) $fixture['adminUserId'],
            'title' => 'Fixture Listening item',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $audioContents = 'synthetic private audio used only by the teardown test';
        $audioKey = "placement-bank/{$centerId}/{$entryId}/fixture-listening.wav";
        $privateDisk->put($audioKey, $audioContents);

        $revisionId = (int) DB::table('placement_item_bank_revisions')->insertGetId([
            'center_id' => $centerId,
            'entry_id' => $entryId,
            'version_number' => 1,
            'status' => 'approved',
            'assessment_skill' => 'listening',
            'target_cefr_level_template_id' => $levelTemplateId,
            'question_type' => 'single_choice',
            'task_type' => 'listen_and_select',
            'learning_objective' => 'Identify one clearly stated detail in a short announcement.',
            'cefr_descriptor' => 'Working A1 descriptor for an isolated fixture; not a live assessment claim.',
            'content_snapshot' => json_encode([
                'prompt' => 'What time does the lesson start?',
                'options' => [
                    ['option_text' => 'Nine o’clock', 'is_correct' => true, 'sort_order' => 0],
                    ['option_text' => 'Ten o’clock', 'is_correct' => false, 'sort_order' => 1],
                ],
                'stimulus' => [
                    'kind' => 'listening_audio',
                    'title' => 'Fixture audio',
                    'transcript' => 'The lesson starts at nine o’clock.',
                    'audio_asset' => [
                        'storage_disk' => 'private',
                        'storage_key' => $audioKey,
                        'original_filename' => 'fixture-listening.wav',
                        'mime_type' => 'audio/wav',
                        'size_bytes' => strlen($audioContents),
                        'checksum_sha256' => hash('sha256', $audioContents),
                        'uploaded_by_user_id' => (int) $fixture['adminUserId'],
                    ],
                ],
                'source_title' => 'E2E fixture only',
                'attribution' => 'Synthetic test material.',
                'content_license' => 'Internal automated test only.',
            ], JSON_THROW_ON_ERROR),
            'created_by_user_id' => (int) $fixture['adminUserId'],
            'approved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('placement_item_bank_reviews')->insert([
            'center_id' => $centerId,
            'placement_item_bank_revision_id' => $revisionId,
            'reviewer_user_id' => (int) $fixture['reviewerUserId'],
            'round' => 1,
            'checklist' => json_encode(array_fill_keys([
                'content_accuracy', 'cefr_alignment', 'task_validity', 'answer_key',
                'distractors', 'language_quality', 'fairness_accessibility', 'source_rights',
            ], 'satisfied'), JSON_THROW_ON_ERROR),
            'decision' => 'approve',
            'note' => 'Synthetic reviewer record used only to verify fixture cleanup.',
            'reviewed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('questions')
            ->where('id', (int) $fixture['questionId'])
            ->update(['source_placement_item_bank_revision_id' => $revisionId]);

        $this->assertDatabaseHas('placement_item_bank_entries', ['id' => $entryId, 'center_id' => $centerId]);
        $this->assertDatabaseHas('placement_item_bank_revisions', ['id' => $revisionId, 'status' => 'approved']);
        $this->assertDatabaseHas('placement_item_bank_reviews', [
            'placement_item_bank_revision_id' => $revisionId,
            'reviewer_user_id' => (int) $fixture['reviewerUserId'],
        ]);
        $this->assertSame(
            $revisionId,
            (int) DB::table('questions')->where('id', (int) $fixture['questionId'])->value('source_placement_item_bank_revision_id')
        );
        $privateDisk->assertExists($audioKey);

        E2EFixtureManager::teardown($centerId);

        $this->assertDatabaseMissing('centers', ['id' => $centerId]);
        $this->assertDatabaseMissing('questions', ['id' => (int) $fixture['questionId']]);
        $this->assertDatabaseMissing('placement_item_bank_reviews', ['placement_item_bank_revision_id' => $revisionId]);
        $this->assertDatabaseMissing('placement_item_bank_revisions', ['id' => $revisionId]);
        $this->assertDatabaseMissing('placement_item_bank_entries', ['id' => $entryId]);
        $privateDisk->assertMissing($audioKey);

        $this->assertPlacementFixtureTriggerExists('placement_item_bank_reviews_immutable_delete');
        $this->assertPlacementFixtureTriggerExists('placement_item_bank_revisions_immutable_delete');
    }

    /**
     * Test 5: Teardown transaction failure preserves storage files (files are deleted only after commit).
     */
    public function test_teardown_transaction_failure_preserves_storage_files(): void
    {
        $privateDisk = Storage::fake('private');

        $fixture = E2EFixtureManager::setup();

        $centerId = $fixture['centerId'];
        $imageKey = $fixture['imageStorageKey'];
        $pdfKey = $fixture['pdfStorageKey'];

        $originalDispatcher = Center::getEventDispatcher();

        Center::setEventDispatcher(
            clone $originalDispatcher
        );

        try {
            Center::deleting(function ($center) use ($centerId): void {
                if ((int) $center->id === (int) $centerId) {
                    throw new \RuntimeException(
                        'Simulated database error during teardown transaction.'
                    );
                }
            });

            try {
                E2EFixtureManager::teardown($centerId);

                $this->fail(
                    'Expected teardown transaction failure.'
                );
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Simulated database error during teardown transaction.',
                    $exception->getMessage()
                );
            }
        } finally {
            Center::setEventDispatcher(
                $originalDispatcher
            );
        }

        // Database transaction must have rolled back.
        $this->assertDatabaseHas('centers', [
            'id' => $centerId,
        ]);

        $this->assertDatabaseHas('lesson_assets', [
            'id' => $fixture['imageAssetId'],
        ]);

        // Files must still exist because DB deletion failed.
        $privateDisk->assertExists($imageKey);
        $privateDisk->assertExists($pdfKey);

        // Retry must now work.
        E2EFixtureManager::teardown($centerId);

        $this->assertDatabaseMissing('centers', [
            'id' => $centerId,
        ]);

        $privateDisk->assertMissing($imageKey);
        $privateDisk->assertMissing($pdfKey);

        // A further retry must also be safe.
        E2EFixtureManager::teardown($centerId);
    }

    /**
     * Test 6: Global level_templates are preserved and unchanged across fixture setup and teardown.
     */
    public function test_global_level_templates_preserved_across_setup_and_teardown(): void
    {
        // Ensure baseline global LevelTemplates exist
        $template1 = LevelTemplate::firstOrCreate(
            ['code' => 'TEST_A1'],
            ['name' => 'Template A1', 'sort_order' => 1, 'is_active' => true]
        );
        $template2 = LevelTemplate::firstOrCreate(
            ['code' => 'TEST_B1'],
            ['name' => 'Template B1', 'sort_order' => 2, 'is_active' => true]
        );

        $beforeSetupTemplateIds = LevelTemplate::query()->orderBy('id')->pluck('id')->all();
        $this->assertNotEmpty($beforeSetupTemplateIds);

        // Fixture setup ensures the global CEFR reference catalogue exists.
        // Snapshot after setup so teardown is tested independently of that seeding.
        $fixture = E2EFixtureManager::setup();
        $this->assertDatabaseHas('centers', ['id' => $fixture['centerId']]);
        $templateIdsBeforeTeardown = LevelTemplate::query()->orderBy('id')->pluck('id')->all();
        $this->assertContains((int) LevelTemplate::query()->where('code', 'A1')->value('id'), $templateIdsBeforeTeardown);
        $this->assertContains((int) LevelTemplate::query()->where('code', 'C2')->value('id'), $templateIdsBeforeTeardown);

        E2EFixtureManager::teardown($fixture['centerId']);
        $this->assertDatabaseMissing('centers', ['id' => $fixture['centerId']]);

        // Teardown must preserve every global reference row created before it began.
        $afterTemplateIds = LevelTemplate::query()->orderBy('id')->pluck('id')->all();
        $this->assertSame(
            $templateIdsBeforeTeardown,
            $afterTemplateIds,
            'Global level_templates reference records must remain completely intact after fixture teardown.'
        );
    }

    /**
     * Test 7: Repeated teardown is idempotent.
     */
    public function test_repeated_teardown_is_idempotent(): void
    {
        $fixture = E2EFixtureManager::setup();
        $centerId = $fixture['centerId'];

        // First teardown
        E2EFixtureManager::teardown($centerId);
        $this->assertDatabaseMissing('centers', ['id' => $centerId]);

        // Second teardown on already deleted center must succeed without throwing
        E2EFixtureManager::teardown($centerId);
        $this->assertTrue(true, 'Repeated teardown completed idempotently.');
    }

    /**
     * Test 8: Rejection of real / ordinary center ID.
     */
    public function test_rejection_of_real_center_id(): void
    {
        // Create an ordinary center (NOT an E2E fixture center)
        $realCenter = Center::create([
            'name' => 'Real Production Center',
            'slug' => 'real-production-center-123',
            'status' => 'active',
            'timezone' => 'UTC',
            'default_locale' => 'en',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SAFETY VIOLATION');

        try {
            E2EFixtureManager::teardown($realCenter->id);
        } finally {
            // Assert that the real center was NOT deleted
            $this->assertDatabaseHas('centers', ['id' => $realCenter->id]);
        }
    }

    /**
     * Test 9: Preservation of unrelated users and centers.
     */
    public function test_preservation_of_unrelated_users_and_centers(): void
    {
        // Create an unrelated center and an unrelated user
        $unrelatedCenter = Center::create([
            'name' => 'Unrelated Academy',
            'slug' => 'unrelated-academy-456',
            'status' => 'active',
            'timezone' => 'UTC',
            'default_locale' => 'en',
        ]);

        $unrelatedUser = User::create([
            'name' => 'Unrelated Teacher',
            'email' => 'teacher@unrelated.example',
            'password' => 'Secret123!',
            'status' => User::STATUS_ACTIVE,
            'token_version' => 1,
        ]);

        CenterUser::create([
            'center_id' => $unrelatedCenter->id,
            'user_id' => $unrelatedUser->id,
            'status' => 'active',
        ]);

        // Now setup and teardown an E2E fixture
        $fixture = E2EFixtureManager::setup();

        // Also add the unrelated user to the fixture center to test multi-center membership protection
        CenterUser::create([
            'center_id' => $fixture['centerId'],
            'user_id' => $unrelatedUser->id,
            'status' => 'active',
        ]);

        // Teardown the fixture
        E2EFixtureManager::teardown($fixture['centerId']);

        // Assert that the unrelated center and user still exist!
        $this->assertDatabaseHas('centers', ['id' => $unrelatedCenter->id]);
        $this->assertDatabaseHas('users', ['id' => $unrelatedUser->id]);
        $this->assertDatabaseHas('center_user', [
            'center_id' => $unrelatedCenter->id,
            'user_id' => $unrelatedUser->id,
        ]);
    }

    private function assertPlacementFixtureTriggerExists(string $triggerName): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $exists = DB::table('sqlite_master')
                ->where('type', 'trigger')
                ->where('name', $triggerName)
                ->exists();
        } else {
            $exists = DB::selectOne(
                'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?',
                [$triggerName]
            ) !== null;
        }

        $this->assertTrue($exists, "Expected teardown to restore database trigger {$triggerName}.");
    }
}
