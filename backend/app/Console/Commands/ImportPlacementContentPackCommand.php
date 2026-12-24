<?php

namespace App\Console\Commands;

use App\Models\Center;
use App\Models\Language;
use App\Models\LevelTemplate;
use App\Models\PlacementItemBankRevision;
use App\Models\User;
use App\Services\Learning\PlacementAssessmentTaxonomy;
use App\Services\Learning\PlacementItemBankService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportPlacementContentPackCommand extends Command
{
    protected $signature = 'placement:import-content-pack
        {--center= : Required center slug}
        {--actor= : Required active center-admin user ID or email}
        {--language= : Center language code (defaults to the pack language)}
        {--commit : Persist all items as Draft revisions; without this option the command is read-only}';

    protected $description = 'Preflight or import an original Placement content pack into a center Item Bank as Draft revisions';

    private const PACK_PATH = 'content/placement/english-core-skills-a1-a2-pilot-draft-v0.1.json';

    public function handle(PlacementItemBankService $bank): int
    {
        $centerSlug = trim((string) $this->option('center'));
        $actorReference = trim((string) $this->option('actor'));

        if ($centerSlug === '' || $actorReference === '') {
            $this->error('Both --center and --actor are required. The command never guesses a destination center or author.');

            return self::FAILURE;
        }

        $center = Center::query()->where('slug', $centerSlug)->first();
        if (! $center) {
            $this->error("Center '{$centerSlug}' was not found.");

            return self::FAILURE;
        }

        $actorQuery = User::query();
        if (filter_var($actorReference, FILTER_VALIDATE_EMAIL)) {
            $actorQuery->where('email', $actorReference);
        } else {
            $actorQuery->whereKey($actorReference);
        }
        $actor = $actorQuery->first();

        if (! $actor instanceof User || ! $actor->isActive() || ! $actor->hasRoleInCenter($center, 'center_admin')) {
            $this->error('An active center administrator in the selected center is required as the item author.');

            return self::FAILURE;
        }

        $path = database_path(self::PACK_PATH);
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('The bundled Placement content pack cannot be read.');

            return self::FAILURE;
        }

        try {
            $pack = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->error('The bundled Placement content pack is not valid JSON.');

            return self::FAILURE;
        }

        if (! is_array($pack) || ($pack['status'] ?? null) !== 'draft_for_expert_review'
            || ! is_array($pack['items'] ?? null) || $pack['items'] === []
            || ! is_array($pack['language'] ?? null) || ! is_array($pack['blueprint'] ?? null)) {
            $this->error('The content pack is missing required metadata or is not in Draft review state.');

            return self::FAILURE;
        }

        $intendedUse = strtolower((string) ($pack['intended_use'] ?? ''));
        if (! str_contains($intendedUse, 'do not use for operational placement')
            || ! str_contains((string) ($pack['assessment_claim'] ?? ''), 'No score bands')) {
            $this->error('The pack must remain a review-only content draft and must not contain operational cut scores.');

            return self::FAILURE;
        }

        $languageCode = trim((string) ($this->option('language') ?: ($pack['language']['code'] ?? '')));
        $language = Language::query()->where('center_id', $center->id)
            ->where('code', $languageCode)->where('is_active', true)->first();
        if (! $language) {
            $this->error("Active language '{$languageCode}' was not found in center '{$center->slug}'.");

            return self::FAILURE;
        }

        $levelCodes = array_values(array_unique(array_map(
            'strval',
            $pack['blueprint']['levels'] ?? []
        )));
        $levels = LevelTemplate::query()->whereIn('code', $levelCodes)->where('is_active', true)->get()->keyBy('code');
        if ($levels->count() !== count($levelCodes)) {
            $missing = array_values(array_diff($levelCodes, $levels->keys()->all()));
            $this->error('Active CEFR templates are missing: '.implode(', ', $missing).'.');

            return self::FAILURE;
        }

        $items = $pack['items'];
        $itemCodes = [];
        $prepared = [];
        $countsBySkill = array_fill_keys(['grammar', 'vocabulary', 'reading', 'listening'], 0);
        $countsByLevel = array_fill_keys($levelCodes, 0);

        try {
            foreach ($items as $index => $item) {
                if (! is_array($item) || ! is_array($item['payload'] ?? null)) {
                    throw new \RuntimeException("Item at index {$index} is malformed.");
                }

                $itemCode = trim((string) ($item['item_code'] ?? ''));
                $title = trim((string) ($item['title'] ?? ''));
                $skill = (string) ($item['assessment_skill'] ?? '');
                $levelCode = (string) ($item['target_cefr_code'] ?? '');
                $payload = $item['payload'];

                if ($itemCode === '' || isset($itemCodes[$itemCode]) || $title === ''
                    || ! array_key_exists($skill, $countsBySkill)
                    || ! array_key_exists($levelCode, $countsByLevel)) {
                    throw new \RuntimeException("Item {$itemCode} has a missing or duplicate code, title, skill, or level.");
                }

                if (($payload['assessment_skill'] ?? null) !== $skill
                    || ($payload['target_cefr_code'] ?? null) !== $levelCode
                    || ($payload['question_type'] ?? null) === null
                    || ($payload['task_type'] ?? null) === null
                    || trim((string) ($payload['prompt'] ?? '')) === ''
                    || trim((string) ($payload['learning_objective'] ?? '')) === ''
                    || trim((string) ($payload['cefr_descriptor'] ?? '')) === '') {
                    throw new \RuntimeException("Item {$itemCode} is missing its skill, level, task, prompt, objective, or descriptor.");
                }

                PlacementAssessmentTaxonomy::assertCompatible((string) $payload['task_type'], (string) $payload['question_type']);
                $options = $payload['options'] ?? [];
                if (! is_array($options) || count($options) < 2
                    || count(array_filter($options, fn ($option): bool => is_array($option) && ($option['is_correct'] ?? false) === true)) !== 1) {
                    throw new \RuntimeException("Item {$itemCode} must have at least two options and exactly one keyed answer.");
                }

                $stimulus = $payload['stimulus'] ?? null;
                if (in_array($skill, ['reading', 'listening'], true)) {
                    $expectedKind = $skill === 'reading' ? 'reading_passage' : 'listening_audio';
                    if (! is_array($stimulus) || ($stimulus['kind'] ?? null) !== $expectedKind) {
                        throw new \RuntimeException("Item {$itemCode} requires a {$expectedKind} stimulus.");
                    }
                    if ($skill === 'listening' && is_array($stimulus['audio_asset'] ?? null)) {
                        throw new \RuntimeException("Item {$itemCode} cannot import an unverified or pre-attached audio asset.");
                    }
                } elseif ($stimulus !== null) {
                    throw new \RuntimeException("Item {$itemCode} cannot contain a Reading or Listening stimulus.");
                }

                $itemCodes[$itemCode] = true;
                $countsBySkill[$skill]++;
                $countsByLevel[$levelCode]++;

                unset($payload['target_cefr_code']);
                $payload['title'] = $title;
                $payload['language_id'] = (int) $language->id;
                $payload['target_cefr_level_template_id'] = (int) $levels->get($levelCode)->id;
                // This stable provenance key makes repeat imports idempotent without changing the question prompt.
                $payload['source_title'] = $pack['pack_id'].'::'.$itemCode;
                $prepared[] = $payload;
            }
        } catch (Throwable $exception) {
            $this->error('Content pack preflight failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $expectedCount = (int) ($pack['blueprint']['total_items'] ?? 0);
        if ($expectedCount < 1 || count($prepared) !== $expectedCount) {
            $this->error("Blueprint expected {$expectedCount} items, but the pack contains ".count($prepared).'.');

            return self::FAILURE;
        }

        $expectedSkills = $pack['blueprint']['skills'] ?? [];
        foreach ($expectedSkills as $skill) {
            if (! array_key_exists($skill, $countsBySkill) || $countsBySkill[$skill] === 0) {
                $this->error("Blueprint skill '{$skill}' has no items.");

                return self::FAILURE;
            }
        }

        $expectedLevels = $pack['blueprint']['levels'] ?? [];
        foreach ($expectedLevels as $level) {
            if (! array_key_exists($level, $countsByLevel) || $countsByLevel[$level] === 0) {
                $this->error("Blueprint level '{$level}' has no items.");

                return self::FAILURE;
            }
        }

        $itemsPerSkill = (int) ($pack['blueprint']['items_per_skill'] ?? 0);
        $itemsPerLevelPerSkill = (int) ($pack['blueprint']['items_per_level_per_skill'] ?? 0);
        if ($itemsPerSkill > 0 && $itemsPerLevelPerSkill > 0) {
            foreach ($expectedSkills as $skill) {
                if ($countsBySkill[$skill] !== $itemsPerSkill) {
                    $this->error("Blueprint expects {$itemsPerSkill} {$skill} items; found {$countsBySkill[$skill]}.");

                    return self::FAILURE;
                }
                foreach ($expectedLevels as $level) {
                    $cellCount = count(array_filter($items, fn ($item): bool =>
                        ($item['assessment_skill'] ?? null) === $skill
                        && ($item['target_cefr_code'] ?? null) === $level
                    ));
                    if ($cellCount !== $itemsPerLevelPerSkill) {
                        $this->error("Blueprint expects {$itemsPerLevelPerSkill} {$skill}/{$level} items; found {$cellCount}.");

                        return self::FAILURE;
                    }
                }
            }
        }

        $provenanceKeys = array_map(
            fn (string $itemCode): string => $pack['pack_id'].'::'.$itemCode,
            array_keys($itemCodes)
        );
        $existingKeys = PlacementItemBankRevision::query()->forCenter((int) $center->id)
            ->get(['content_snapshot'])
            ->map(fn (PlacementItemBankRevision $revision): ?string => $revision->content_snapshot['source_title'] ?? null)
            ->filter(fn ($sourceTitle): bool => is_string($sourceTitle) && in_array($sourceTitle, $provenanceKeys, true))
            ->unique()->values()->all();

        if (count($existingKeys) === count($provenanceKeys)) {
            $this->info("The complete pack '{$pack['pack_id']}' is already imported; no entries were changed.");

            return self::SUCCESS;
        }
        if ($existingKeys !== []) {
            $this->error('A partial copy of this pack already exists in the selected center. No rows were changed; resolve the partial import before retrying.');

            return self::FAILURE;
        }

        $mode = (bool) $this->option('commit') ? 'COMMIT' : 'DRY RUN';
        $this->info("[{$mode}] Center: {$center->slug} · Language: {$language->code} · Author: {$actor->email}");
        $this->line('  Items: '.count($prepared));
        foreach ($countsBySkill as $skill => $count) {
            $this->line("  {$skill}: {$count}");
        }
        foreach ($countsByLevel as $level => $count) {
            $this->line("  {$level}: {$count}");
        }

        if (! $this->option('commit')) {
            $this->comment(count($prepared).' draft items would be created. No database writes were made.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($bank, $center, $actor, $prepared): void {
                foreach ($prepared as $item) {
                    $bank->create($center, $actor, $item);
                }
            }, 3);
        } catch (Throwable $exception) {
            $this->error('Import transaction rolled back: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info(count($prepared).' draft items imported. Every new revision remains Draft; no reviews, approvals, audio files, or score bands were created.');

        return self::SUCCESS;
    }
}
