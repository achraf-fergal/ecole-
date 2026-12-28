<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Language;
use App\Models\LevelTemplate;
use App\Models\PlacementItemBankEntry;
use App\Models\PlacementItemBankRevision;
use App\Models\PlacementStimulus;
use App\Models\PlacementTestRevision;
use App\Models\Question;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\LevelTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use Tests\TestCase;

class PlacementItemBankTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['learning.media.upload_disk' => 'private', 'learning.media.allowed_disks' => ['private', 's3']]);
        $this->seed(RoleSeeder::class);
        $this->seed(LevelTemplateSeeder::class);
    }

    public function test_item_requires_two_independent_reviewers_and_import_keeps_source_revision_provenance(): void
    {
        [$center, $author, $language] = $this->context();
        $testCreator = $this->userWithRoles($center, ['center_admin']);
        $testCreatorToken = $this->tokenFor($testCreator);
        $reviewerOne = $this->userWithRoles($center, ['center_admin', 'assessment_reviewer']);
        $reviewerTwo = $this->userWithRoles($center, ['center_admin', 'assessment_reviewer']);
        $base = "/api/centers/{$center->slug}";
        $authorToken = $this->tokenFor($author);
        $payload = $this->bankPayload($language, 'reading');
        $payload['task_type'] = 'read_and_select';
        $payload['stimulus'] = [
            'kind' => 'reading_passage', 'title' => 'Shared passage',
            'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'A short passage shared by two related questions.']]],
            'attribution' => 'Created by the language center.',
            'content_license' => 'Original content owned by the language center.',
        ];

        $created = $this->withHeader('Authorization', "Bearer {$authorToken}")
            ->postJson("{$base}/admin/placement-item-bank", $payload)
            ->assertCreated()
            ->assertJsonPath('data.latest_revision.status', 'draft');
        $entryId = (int) $created->json('data.id');
        $revisionId = (int) $created->json('data.latest_revision.id');

        $this->withHeader('Authorization', "Bearer {$authorToken}")
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/reviews", $this->reviewPayload())
            ->assertForbidden();

        $notApplicable = $this->reviewPayload();
        $notApplicable['checklist']['source_rights'] = 'not_applicable';
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewerOne))
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/reviews", $notApplicable)
            ->assertUnprocessable();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewerOne))
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/reviews", $this->reviewPayload())
            ->assertCreated()->assertJsonPath('data.round', 1);
        $adminToken = $this->tokenFor($author);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/publish", [])
            ->assertStatus(409);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewerTwo))
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/reviews", $this->reviewPayload())
            ->assertCreated();

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/publish", [])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $secondPayload = $payload;
        $secondPayload['title'] = 'Second item using the same passage';
        $secondPayload['prompt'] = 'Which statement is supported by the passage?';
        $secondCreated = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-item-bank", $secondPayload)
            ->assertCreated();
        $secondEntryId = (int) $secondCreated->json('data.id');
        $secondRevisionId = (int) $secondCreated->json('data.latest_revision.id');
        foreach ([$reviewerOne, $reviewerTwo] as $reviewer) {
            $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewer))
                ->postJson("{$base}/admin/placement-item-bank/{$secondEntryId}/revisions/{$secondRevisionId}/reviews", $this->reviewPayload())
                ->assertCreated();
        }
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-item-bank/{$secondEntryId}/revisions/{$secondRevisionId}/publish", [])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $editingPayload = $payload;
        $editingPayload['title'] = 'Next draft while the approved revision remains live';
        $editingPayload['prompt'] = 'Choose the best meaning in the revised item.';
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-item-bank/{$entryId}", $editingPayload)
            ->assertOk()->assertJsonPath('data.latest_revision.version_number', 2)
            ->assertJsonPath('data.latest_revision.status', 'draft');
        $this->assertDatabaseHas('placement_item_bank_revisions', [
            'id' => $revisionId, 'status' => 'approved',
        ]);

        $test = $this->withHeader('Authorization', "Bearer {$testCreatorToken}")
            ->postJson("{$base}/admin/placement-tests", $this->placementTestPayload($language))
            ->assertCreated();
        $testId = (int) $test->json('data.id');

        $imported = $this->withHeader('Authorization', "Bearer {$testCreatorToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/item-bank-imports", ['revision_ids' => [$revisionId, $secondRevisionId]])
            ->assertCreated()->assertJsonPath('data.imported_count', 2);

        $question = Question::query()->where('source_placement_item_bank_revision_id', $revisionId)->firstOrFail();
        $importedQuestions = Question::query()->whereIn('source_placement_item_bank_revision_id', [$revisionId, $secondRevisionId])->orderBy('id')->get();
        $this->assertCount(2, $importedQuestions);
        $this->assertNotNull($importedQuestions[0]->placement_stimulus_id);
        $this->assertSame((int) $importedQuestions[0]->placement_stimulus_id, (int) $importedQuestions[1]->placement_stimulus_id);
        $testRevision = PlacementTestRevision::query()->where('placement_test_id', $testId)->orderByDesc('version_number')->firstOrFail();
        $snapshotItem = collect($testRevision->questions_snapshot)->firstWhere('source_placement_item_bank_revision_id', $revisionId);
        $this->assertSame((int) $author->id, (int) $snapshotItem['item_author_user_id']);
        $authorReviewPayload = [
            'question_id' => (int) $snapshotItem['id'],
            'stage' => 'pre_pilot',
            'round' => 1,
            'decision' => 'approved_for_pilot',
            'note' => 'The original bank author must not review this imported item.',
            'checklist' => array_fill_keys(['target_alignment', 'objective_alignment', 'linguistic_clarity', 'answer_key', 'distractors', 'fairness_accessibility', 'stimulus_rights_quality'], 'satisfied'),
        ];
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$testRevision->id}/item-reviews", $authorReviewPayload)
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$testCreatorToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/item-bank-imports", ['revision_ids' => [$revisionId]])
            ->assertCreated()->assertJsonPath('data.imported_count', 1);
        $reimportedQuestion = Question::query()->where('source_placement_item_bank_revision_id', $revisionId)->orderByDesc('id')->firstOrFail();
        $this->assertSame((int) $importedQuestions[0]->placement_stimulus_id, (int) $reimportedQuestion->placement_stimulus_id,
            'A previously imported stimulus is reused across a separate import request into the same Exercise.');
        $this->assertSame(1, PlacementStimulus::query()->where('exercise_id', $test->json('data.exercise_id'))->where('kind', PlacementStimulus::READING)->count());
        $this->assertSame((int) $test->json('data.exercise_id'), (int) $question->exercise_id);
        $this->assertDatabaseHas('placement_item_bank_revisions', [
            'id' => $revisionId, 'center_id' => $center->id, 'status' => 'approved',
        ]);
        $this->assertDatabaseHas('placement_test_revisions', [
            'id' => (int) $test->json('data.draft_revision.id'),
            'center_id' => $center->id,
        ]);

        $latestSnapshot = DB::table('placement_test_revisions')
            ->where('id', (int) $imported->json('data.draft_revision_id'))
            ->value('questions_snapshot');
        $latestQuestions = json_decode((string) $latestSnapshot, true, flags: JSON_THROW_ON_ERROR);
        $importedSnapshotQuestion = collect($latestQuestions)->firstWhere('source_placement_item_bank_revision_id', $revisionId);
        $this->assertNotNull($importedSnapshotQuestion);
    }

    public function test_original_english_a1_a2_pack_can_be_saved_as_unpublished_item_bank_drafts(): void
    {
        [$center, $author, $language] = $this->context();
        $base = "/api/centers/{$center->slug}/admin/placement-item-bank";
        $token = $this->tokenFor($author);
        $packPath = database_path('content/placement/english-core-skills-a1-a2-pilot-draft-v0.1.json');
        $pack = json_decode((string) file_get_contents($packPath), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('draft_for_expert_review', $pack['status']);
        $this->assertCount(16, $pack['items']);

        $createdRevisionIds = [];
        foreach ($pack['items'] as $item) {
            $payload = $item['payload'];
            $payload['title'] = $item['title'];
            $payload['language_id'] = (int) $language->id;
            $payload['target_cefr_level_template_id'] = (int) LevelTemplate::query()
                ->where('code', $item['target_cefr_code'])->value('id');
            unset($payload['target_cefr_code']);
            $payload['source_title'] = $pack['pack_id'];

            $response = $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson($base, $payload)
                ->assertCreated()
                ->assertJsonPath('data.latest_revision.status', 'draft')
                ->assertJsonPath('data.latest_revision.assessment_skill', $item['assessment_skill']);

            $revisionId = (int) $response->json('data.latest_revision.id');
            $createdRevisionIds[] = $revisionId;
            $revision = PlacementItemBankRevision::query()->findOrFail($revisionId);

            $this->assertSame($item['payload']['prompt'], $revision->content_snapshot['prompt']);
            $this->assertSame($pack['pack_id'], $revision->content_snapshot['source_title']);
            $this->assertSame($item['payload']['task_type'], $revision->task_type);
            $this->assertSame($item['payload']['target_cefr_code'], $revision->targetCefrLevel?->code);
            $this->assertSame(1, collect($revision->content_snapshot['options'])->where('is_correct', true)->count());

            if ($item['assessment_skill'] === 'listening') {
                $this->assertSame('listening_audio', $revision->content_snapshot['stimulus']['kind']);
                $this->assertNull($revision->content_snapshot['stimulus']['audio_asset']);
                $this->assertNotEmpty($revision->content_snapshot['stimulus']['transcript']);
            }
            if ($item['assessment_skill'] === 'reading') {
                $this->assertSame('reading_passage', $revision->content_snapshot['stimulus']['kind']);
                $this->assertNotEmpty($revision->content_snapshot['stimulus']['reading_content']['blocks']);
            }
        }

        $this->assertCount(16, array_unique($createdRevisionIds));
        $this->assertSame(16, PlacementItemBankEntry::query()->forCenter((int) $center->id)->count());
        $this->assertSame(16, PlacementItemBankRevision::query()->forCenter((int) $center->id)->where('status', 'draft')->count());
        $this->assertSame(0, PlacementItemBankRevision::query()->forCenter((int) $center->id)->where('status', 'approved')->count());
        $this->assertSame(8, PlacementItemBankRevision::query()->forCenter((int) $center->id)->whereHas('targetCefrLevel', fn ($query) => $query->where('code', 'A1'))->count());
        $this->assertSame(8, PlacementItemBankRevision::query()->forCenter((int) $center->id)->whereHas('targetCefrLevel', fn ($query) => $query->where('code', 'A2'))->count());
    }

    public function test_english_content_pack_is_dry_run_by_default_and_commit_is_idempotent(): void
    {
        [$center, $author] = $this->context();
        $packPath = database_path('content/placement/english-core-skills-a1-a2-pilot-draft-v0.2.json');
        $pack = json_decode((string) file_get_contents($packPath), true, flags: JSON_THROW_ON_ERROR);

        $dryRunExit = Artisan::call('placement:import-content-pack', [
            '--center' => $center->slug,
            '--actor' => $author->email,
        ]);
        $this->assertSame(0, $dryRunExit, Artisan::output());
        $this->assertSame(0, PlacementItemBankEntry::query()->forCenter((int) $center->id)->count(),
            'The default command mode must not modify the bank.');

        $commitExit = Artisan::call('placement:import-content-pack', [
            '--center' => $center->slug,
            '--actor' => $author->email,
            '--commit' => true,
        ]);
        $this->assertSame(0, $commitExit, Artisan::output());
        $this->assertSame(16, PlacementItemBankEntry::query()->forCenter((int) $center->id)->count());
        $this->assertSame(16, PlacementItemBankRevision::query()->forCenter((int) $center->id)->where('status', 'draft')->count());
        $this->assertSame(0, PlacementItemBankRevision::query()->forCenter((int) $center->id)->where('status', 'approved')->count());

        $revisions = PlacementItemBankRevision::query()->forCenter((int) $center->id)->with('targetCefrLevel')->get();
        $this->assertSame(16, $revisions->count());
        $this->assertSame(16, $revisions->pluck('content_snapshot.source_title')->unique()->count(),
            'Each imported item records its pack and item code as stable provenance.');
        $this->assertSame(8, $revisions->where('targetCefrLevel.code', 'A1')->count());
        $this->assertSame(8, $revisions->where('targetCefrLevel.code', 'A2')->count());
        $this->assertSame(4, $revisions->where('assessment_skill', 'grammar')->count());
        $this->assertSame(4, $revisions->where('assessment_skill', 'vocabulary')->count());
        $this->assertSame(4, $revisions->where('assessment_skill', 'reading')->count());
        $this->assertSame(4, $revisions->where('assessment_skill', 'listening')->count());
        $this->assertSame(0, $revisions->filter(fn ($revision) => $revision->assessment_skill === 'listening'
            && is_array($revision->content_snapshot['stimulus']['audio_asset'] ?? null))->count(),
            'The pack cannot manufacture a verified audio asset.');

        $a1Listening = $revisions->first(fn ($revision) => $revision->assessment_skill === 'listening'
            && $revision->targetCefrLevel?->code === 'A1');
        $this->assertStringContainsString('Listening to audio media and recordings', $a1Listening->cefr_descriptor);
        $a2Reading = $revisions->first(fn ($revision) => $revision->assessment_skill === 'reading'
            && $revision->targetCefrLevel?->code === 'A2');
        $this->assertStringContainsString('Overall reading comprehension', $a2Reading->cefr_descriptor);
        $a2ReadingSnapshot = $revisions->first(fn ($revision) => $revision->assessment_skill === 'reading'
            && $revision->targetCefrLevel?->code === 'A2');
        $this->assertSame('read_and_select', $a2ReadingSnapshot->task_type);

        $repeatExit = Artisan::call('placement:import-content-pack', [
            '--center' => $center->slug,
            '--actor' => $author->email,
            '--commit' => true,
        ]);
        $this->assertSame(0, $repeatExit, Artisan::output());
        $this->assertSame(16, PlacementItemBankEntry::query()->forCenter((int) $center->id)->count(),
            'Re-running a complete pack import must not create duplicates.');
    }

    public function test_content_pack_import_requires_an_active_center_admin_actor(): void
    {
        [$center] = $this->context();
        $student = $this->userWithRoles($center, ['student']);

        $exitCode = Artisan::call('placement:import-content-pack', [
            '--center' => $center->slug,
            '--actor' => $student->email,
        ]);

        $this->assertSame(1, $exitCode, 'Non-admin actors must not even receive a writable import path.');
        $this->assertStringContainsString('active center administrator', strtolower(Artisan::output()));
        $this->assertSame(0, PlacementItemBankEntry::query()->forCenter((int) $center->id)->count());
    }

    public function test_listening_bank_revision_uploads_private_audio_and_exposes_only_a_temporary_preview(): void
    {
        [$center, , $language] = $this->context();
        $audioAuthor = $this->userWithRoles($center, ['center_admin']);
        $anotherAdmin = $this->userWithRoles($center, ['center_admin']);
        $reviewerOne = $this->userWithRoles($center, ['center_admin', 'assessment_reviewer']);
        $reviewerTwo = $this->userWithRoles($center, ['center_admin', 'assessment_reviewer']);
        $base = "/api/centers/{$center->slug}";
        $authorToken = $this->tokenFor($audioAuthor);

        $payload = $this->bankPayload($language, 'listening');
        $payload['task_type'] = 'listen_and_select';
        $payload['stimulus'] = [
            'kind' => 'listening_audio',
            'title' => 'Private Listening recording',
            'transcript' => 'A staff-only transcript for the isolated upload test.',
            'attribution' => 'Original test fixture.',
            'content_license' => 'Internal automated test only.',
        ];

        $created = $this->withHeader('Authorization', "Bearer {$authorToken}")
            ->postJson("{$base}/admin/placement-item-bank", $payload)
            ->assertCreated()
            ->assertJsonPath('data.latest_revision.status', 'draft');
        $entryId = (int) $created->json('data.id');
        $revisionId = (int) $created->json('data.latest_revision.id');

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewerOne))
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/publish", [])
            ->assertUnprocessable();

        $audioData = str_repeat(chr(1), 512);
        $waveBytes = 'RIFF'.pack('V', 36 + strlen($audioData)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($audioData)).$audioData;
        $upload = UploadedFile::fake()->createWithContent('listening-sample.wav', $waveBytes);
        $uploaded = $this->withHeader('Authorization', "Bearer {$authorToken}")
            ->post("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/audio", ['audio' => $upload])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.content.stimulus.audio_asset.available', true)
            ->assertJsonPath('data.content.stimulus.audio_asset.original_filename', 'listening-sample.wav');

        $publicAudio = $uploaded->json('data.content.stimulus.audio_asset');
        $this->assertArrayNotHasKey('storage_key', $publicAudio);
        $this->assertArrayNotHasKey('checksum_sha256', $publicAudio);

        $revision = PlacementItemBankRevision::query()->findOrFail($revisionId);
        $storedAudio = $revision->content_snapshot['stimulus']['audio_asset'];
        $this->assertSame('private', $storedAudio['storage_disk']);
        $this->assertSame(hash('sha256', $waveBytes), $storedAudio['checksum_sha256']);
        $this->assertSame(strlen($waveBytes), $storedAudio['size_bytes']);
        Storage::disk('private')->assertExists($storedAudio['storage_key']);

        $authorPreview = $this->withHeader('Authorization', "Bearer {$authorToken}")
            ->getJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/audio-preview")
            ->assertOk()
            ->assertJsonPath('data.mime_type', 'audio/x-wav')
            ->json('data');
        $this->assertNotEmpty($authorPreview['url']);
        $this->assertStringContainsString('signature=', $authorPreview['url']);
        $this->get($authorPreview['url'])
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/x-wav');

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($anotherAdmin))
            ->getJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/audio-preview")
            ->assertForbidden();

        foreach ([$reviewerOne, $reviewerTwo] as $reviewer) {
            $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewer))
                ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/reviews", $this->reviewPayload())
                ->assertCreated();
        }

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewerOne))
            ->postJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/publish", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $preview = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($reviewerTwo))
            ->getJson("{$base}/admin/placement-item-bank/{$entryId}/revisions/{$revisionId}/audio-preview")
            ->assertOk()
            ->assertJsonPath('data.mime_type', 'audio/x-wav')
            ->json('data');
        $this->assertNotEmpty($preview['url']);
        $this->assertStringContainsString('signature=', $preview['url']);

        $this->get($preview['url'])
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/x-wav');
    }

    public function test_item_bank_rejects_task_types_that_do_not_belong_to_the_selected_skill(): void
    {
        [$center, $author, $language] = $this->context();
        $payload = $this->bankPayload($language, 'grammar');
        $payload['task_type'] = 'extended_reading';
        $payload['question_type'] = 'single_choice';

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
            ->postJson("/api/centers/{$center->slug}/admin/placement-item-bank", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task_type']);
    }

    public function test_item_bank_rejects_task_and_response_type_mismatch(): void
    {
        [$center, $author, $language] = $this->context();
        $payload = $this->bankPayload($language, 'grammar');
        $payload['question_type'] = 'true_false';

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
            ->postJson("/api/centers/{$center->slug}/admin/placement-item-bank", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['question_type']);
    }

    public function test_editing_a_bank_entry_creates_a_new_draft_version_and_never_rewrites_the_old_content(): void
    {
        [$center, $author, $language] = $this->context();
        $token = $this->tokenFor($author);
        $base = "/api/centers/{$center->slug}";
        $created = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-item-bank", $this->bankPayload($language, 'vocabulary'))
            ->assertCreated();
        $entryId = (int) $created->json('data.id');
        $firstRevisionId = (int) $created->json('data.latest_revision.id');
        $updatedPayload = $this->bankPayload($language, 'vocabulary');
        $updatedPayload['title'] = 'Revised vocabulary item';
        $updatedPayload['prompt'] = 'Choose the best meaning of the revised word.';

        $updated = $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("{$base}/admin/placement-item-bank/{$entryId}", $updatedPayload)
            ->assertOk()
            ->assertJsonPath('data.latest_revision.version_number', 2)
            ->assertJsonPath('data.latest_revision.content.prompt', 'Choose the best meaning of the revised word.');

        $first = PlacementItemBankRevision::query()->findOrFail($firstRevisionId);
        $this->assertSame('Choose the best meaning of the word.', $first->content_snapshot['prompt']);
        $this->assertSame('Vocabulary item', $first->content_snapshot['title']);
        $this->assertSame('superseded', $first->status);
        $this->assertSame(2, (int) $updated->json('data.latest_revision.version_number'));
    }

    public function test_bank_entries_and_imports_are_isolated_by_center(): void
    {
        [$center, $author, $language] = $this->context();
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
            ->postJson("/api/centers/{$center->slug}/admin/placement-item-bank", $this->bankPayload($language, 'grammar'))
            ->assertCreated();
        $entryId = (int) $created->json('data.id');

        $otherCenter = Center::factory()->create();
        $otherAdmin = $this->userWithRoles($otherCenter, ['center_admin', 'assessment_reviewer']);
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherAdmin))
            ->getJson("/api/centers/{$otherCenter->slug}/admin/placement-item-bank/{$entryId}")
            ->assertNotFound();
    }

    public function test_item_bank_api_returns_real_pagination_metadata_and_stable_pages(): void
    {
        [$center, $author, $language] = $this->context();
        for ($index = 1; $index <= 30; $index++) {
            $entry = PlacementItemBankEntry::query()->create([
                'center_id' => $center->id,
                'language_id' => $language->id,
                'created_by_user_id' => $author->id,
                'title' => 'Pagination item '.$index,
                'status' => PlacementItemBankEntry::STATUS_ACTIVE,
            ]);
            $entry->revisions()->create([
                'center_id' => $center->id,
                'version_number' => 1,
                'status' => PlacementItemBankRevision::STATUS_DRAFT,
                'assessment_skill' => 'grammar',
                'target_cefr_level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
                'question_type' => 'single_choice',
                'task_type' => 'selected_response',
                'learning_objective' => 'Recognize a basic grammatical structure.',
                'cefr_descriptor' => 'Can use familiar basic grammatical patterns.',
                'content_snapshot' => [
                    'prompt' => 'Choose the correct form.',
                    'options' => [
                        ['option_text' => 'Correct', 'is_correct' => true, 'sort_order' => 0],
                        ['option_text' => 'Incorrect', 'is_correct' => false, 'sort_order' => 1],
                    ],
                ],
                'created_by_user_id' => $author->id,
            ]);
        }

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
            ->getJson("/api/centers/{$center->slug}/admin/placement-item-bank?page=2&per_page=10")
            ->assertOk()
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.last_page', 3)
            ->assertJsonPath('data.meta.per_page', 10)
            ->assertJsonPath('data.meta.total', 30);

        $this->assertCount(10, $response->json('data.items'));
        $this->assertNotSame(
            array_column($this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
                ->getJson("/api/centers/{$center->slug}/admin/placement-item-bank?page=1&per_page=10")
                ->json('data.items'), 'id'),
            array_column($response->json('data.items'), 'id')
        );
    }

    public function test_item_bank_handles_one_thousand_entries_with_bounded_pages_and_no_n_plus_one_listing_queries(): void
    {
        [$center, $author, $language] = $this->context();
        $now = now();
        $levelId = (int) LevelTemplate::query()->where('code', 'A1')->value('id');
        $firstEntryId = (int) (DB::table('placement_item_bank_entries')->max('id') ?? 0) + 1;
        $firstRevisionId = (int) (DB::table('placement_item_bank_revisions')->max('id') ?? 0) + 1;
        $entries = [];
        $revisions = [];

        for ($index = 0; $index < 1000; $index++) {
            $entryId = $firstEntryId + $index;
            $entries[] = [
                'id' => $entryId,
                'center_id' => $center->id,
                'language_id' => $language->id,
                'created_by_user_id' => $author->id,
                'title' => 'High-volume bank entry '.$index,
                'status' => PlacementItemBankEntry::STATUS_ACTIVE,
                'created_at' => $now,
                'updated_at' => $now->copy()->addSeconds($index),
            ];
            $revisions[] = [
                'id' => $firstRevisionId + $index,
                'center_id' => $center->id,
                'entry_id' => $entryId,
                'version_number' => 1,
                'status' => PlacementItemBankRevision::STATUS_DRAFT,
                'assessment_skill' => 'grammar',
                'target_cefr_level_template_id' => $levelId,
                'question_type' => 'single_choice',
                'task_type' => 'selected_response',
                'learning_objective' => 'Recognize a familiar grammatical structure.',
                'cefr_descriptor' => 'A working descriptor for the A1 content review.',
                'content_snapshot' => json_encode([
                    'prompt' => 'Choose the correct form for item '.$index.'.',
                    'options' => [
                        ['option_text' => 'Correct', 'is_correct' => true, 'sort_order' => 0],
                        ['option_text' => 'Incorrect', 'is_correct' => false, 'sort_order' => 1],
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_by_user_id' => $author->id,
                'approved_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($entries, 250) as $chunk) {
            DB::table('placement_item_bank_entries')->insert($chunk);
        }
        foreach (array_chunk($revisions, 250) as $chunk) {
            DB::table('placement_item_bank_revisions')->insert($chunk);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
                ->getJson("/api/centers/{$center->slug}/admin/placement-item-bank?page=1&per_page=100")
                ->assertOk()
                ->assertJsonPath('data.meta.current_page', 1)
                ->assertJsonPath('data.meta.per_page', 100)
                ->assertJsonPath('data.meta.total', 1000);
            $queryCount = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(100, $response->json('data.items'));
        $this->assertLessThanOrEqual(
            20,
            $queryCount,
            "Listing 100 of 1,000 bank entries should use a bounded eager-loaded query count, not one query per row. Actual: {$queryCount}."
        );

        $lastPage = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($author))
            ->getJson("/api/centers/{$center->slug}/admin/placement-item-bank?page=10&per_page=100")
            ->assertOk()
            ->assertJsonPath('data.meta.current_page', 10)
            ->assertJsonPath('data.meta.last_page', 10);

        $this->assertCount(100, $lastPage->json('data.items'));
        $this->assertNotSame(
            array_column($response->json('data.items'), 'id'),
            array_column($lastPage->json('data.items'), 'id')
        );
    }

    private function context(): array
    {
        $center = Center::factory()->create();
        $author = $this->userWithRoles($center, ['center_admin', 'assessment_reviewer']);
        $language = Language::factory()->for($center)->create(['code' => 'en', 'name' => 'English']);

        return [$center, $author, $language];
    }

    private function userWithRoles(Center $center, array $roles): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create([
            'center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active',
        ]);
        $roleIds = Role::query()->whereIn('key', $roles)->pluck('id')->all();
        $membership->roles()->attach($roleIds);

        return $user;
    }

    private function tokenFor(User $user): string
    {
        /** @var JWTGuard $guard */
        $guard = auth('api');

        return $guard->login($user);
    }

    private function bankPayload(Language $language, string $skill): array
    {
        return [
            'title' => ucfirst($skill).' item',
            'language_id' => $language->id,
            'assessment_skill' => $skill,
            'target_cefr_level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
            'question_type' => 'single_choice',
            'task_type' => 'selected_response',
            'learning_objective' => 'Identify a basic meaning in a short context.',
            'cefr_descriptor' => 'Can understand familiar words and simple phrases.',
            'prompt' => 'Choose the best meaning of the word.',
            'explanation' => 'The correct option matches the target meaning.',
            'points' => 1,
            'options' => [
                ['option_text' => 'Correct meaning', 'is_correct' => true, 'sort_order' => 0],
                ['option_text' => 'Incorrect meaning', 'is_correct' => false, 'sort_order' => 1],
            ],
            'source_title' => 'Original item authoring',
            'source_url' => null,
            'attribution' => 'Created by the language center.',
            'content_license' => 'Original content owned by the language center.',
            'accessibility_notes' => 'No color-only or audio-only response cue.',
        ];
    }

    private function placementTestPayload(Language $language): array
    {
        $a1 = (int) LevelTemplate::query()->where('code', 'A1')->value('id');
        $b1 = (int) LevelTemplate::query()->where('code', 'B1')->value('id');

        return [
            'language_id' => $language->id,
            'title' => 'Bank import test',
            'instructions' => 'Answer all questions.',
            'max_attempts' => 1,
            'scoring_rules' => ['bands' => [
                ['min_score' => 0, 'max_score' => 49.99, 'level_template_id' => $a1],
                ['min_score' => 50, 'max_score' => 100, 'level_template_id' => $b1],
            ]],
            'blueprint' => ['skills' => array_fill_keys(['grammar', 'vocabulary', 'reading', 'listening'], ['required' => true, 'min_questions' => 1])],
            'questions' => array_map(fn (string $skill): array => [
                'prompt' => "Choose the {$skill} answer.",
                'question_type' => 'single_choice',
                'assessment_skill' => $skill,
                'target_cefr_level_template_id' => $a1,
                'points' => 1,
                'options' => [
                    ['option_text' => 'Correct', 'is_correct' => true],
                    ['option_text' => 'Incorrect', 'is_correct' => false],
                ],
            ], ['grammar', 'vocabulary', 'reading', 'listening']),
        ];
    }

    private function reviewPayload(): array
    {
        return [
            'decision' => 'approve',
            'note' => 'Reviewed against the published item quality checklist.',
            'checklist' => array_fill_keys([
                'content_accuracy', 'cefr_alignment', 'task_validity', 'answer_key',
                'distractors', 'language_quality', 'fairness_accessibility', 'source_rights',
            ], 'satisfied'),
        ];
    }
}
