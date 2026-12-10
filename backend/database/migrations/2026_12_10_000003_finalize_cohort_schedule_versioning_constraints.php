<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $unbackfilled = DB::table('cohort_schedules')
            ->whereNull('schedule_version_id')
            ->orWhereNull('slot_key')
            ->exists();

        if ($unbackfilled) {
            throw new RuntimeException('Cannot finalize cohort_schedules constraints before running php artisan cohort-schedules:backfill-versions.');
        }

        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('DROP INDEX IF EXISTS cohort_schedules_slot_unique');
        } else {
            Schema::table('cohort_schedules', function (Blueprint $table): void {
                $table->dropUnique('cohort_schedules_slot_unique');
                $table->unsignedBigInteger('schedule_version_id')->nullable(false)->change();
                $table->char('slot_key', 36)->nullable(false)->change();
            });
        }

        $this->installSlotImmutabilityTriggers();
    }

    public function down(): void
    {
        $hasMultiVersionHistory = DB::table('cohort_schedule_versions')
            ->where('version_number', '>', 1)
            ->orWhere('is_baseline_backfill', false)
            ->exists();

        if ($hasMultiVersionHistory) {
            throw new RuntimeException('Rollback blocked: cohort schedule version history exists and cannot be collapsed into legacy version-blind uniqueness.');
        }

        $hasDuplicateLegacySlots = DB::table('cohort_schedules')
            ->select('center_id', 'cohort_id', 'day_of_week', 'start_time')
            ->groupBy('center_id', 'cohort_id', 'day_of_week', 'start_time')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateLegacySlots) {
            throw new RuntimeException('Rollback blocked: duplicate weekly slots exist across schedule versions.');
        }

        $this->dropSlotImmutabilityTriggers();

        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS cohort_schedules_slot_unique ON cohort_schedules (center_id, cohort_id, day_of_week, start_time)');
        } else {
            Schema::table('cohort_schedules', function (Blueprint $table): void {
                $table->unsignedBigInteger('schedule_version_id')->nullable()->change();
                $table->char('slot_key', 36)->nullable()->change();
                $table->unique(
                    ['center_id', 'cohort_id', 'day_of_week', 'start_time'],
                    'cohort_schedules_slot_unique'
                );
            });
        }
    }

    private function installSlotImmutabilityTriggers(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared(
                "CREATE TRIGGER cs_immutability_insert BEFORE INSERT ON cohort_schedules
                WHEN NEW.schedule_version_id IS NULL
                    OR NEW.slot_key IS NULL
                    OR EXISTS (
                        SELECT 1 FROM cohort_schedule_versions
                        WHERE id = NEW.schedule_version_id
                          AND status IN ('published', 'superseded', 'withdrawn', 'discarded')
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Slot requires a draft cohort schedule version and non-null slot_key');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER cs_immutability_update BEFORE UPDATE ON cohort_schedules
                WHEN NEW.schedule_version_id IS NULL
                    OR NEW.slot_key IS NULL
                    OR EXISTS (
                        SELECT 1 FROM cohort_schedule_versions
                        WHERE id = OLD.schedule_version_id
                          AND status IN ('published', 'superseded', 'withdrawn', 'discarded')
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Cannot modify slots belonging to a non-draft cohort schedule version');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER cs_immutability_delete BEFORE DELETE ON cohort_schedules
                WHEN EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = OLD.schedule_version_id
                      AND status IN ('published', 'superseded', 'withdrawn', 'discarded')
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Cannot delete slots belonging to a non-draft cohort schedule version');
                END"
            );

            return;
        }

        DB::unprepared(
            "CREATE TRIGGER cs_immutability_insert BEFORE INSERT ON cohort_schedules FOR EACH ROW
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = NEW.schedule_version_id
                      AND status IN ('published', 'superseded', 'withdrawn', 'discarded')
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot insert slots into a non-draft cohort schedule version';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER cs_immutability_update BEFORE UPDATE ON cohort_schedules FOR EACH ROW
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = OLD.schedule_version_id
                      AND status IN ('published', 'superseded', 'withdrawn', 'discarded')
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot modify slots belonging to a non-draft cohort schedule version';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER cs_immutability_delete BEFORE DELETE ON cohort_schedules FOR EACH ROW
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = OLD.schedule_version_id
                      AND status IN ('published', 'superseded', 'withdrawn', 'discarded')
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete slots belonging to a non-draft cohort schedule version';
                END IF;
            END"
        );
    }

    private function dropSlotImmutabilityTriggers(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS cs_immutability_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_immutability_update');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_immutability_delete');
    }
};
