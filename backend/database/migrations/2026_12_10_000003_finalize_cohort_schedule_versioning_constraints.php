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

        $this->installImmutabilityTriggers();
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

        $this->dropImmutabilityTriggers();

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

    private function installImmutabilityTriggers(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared(
                "CREATE TRIGGER cs_immutability_insert BEFORE INSERT ON cohort_schedules
                WHEN NEW.schedule_version_id IS NULL
                    OR NEW.slot_key IS NULL
                    OR NOT EXISTS (
                        SELECT 1 FROM cohort_schedule_versions
                        WHERE id = NEW.schedule_version_id
                          AND center_id = NEW.center_id
                          AND cohort_id = NEW.cohort_id
                          AND status = 'draft'
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Slot requires a matching draft cohort schedule version and non-null slot_key');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER cs_immutability_update BEFORE UPDATE ON cohort_schedules
                WHEN NEW.schedule_version_id IS NULL
                    OR NEW.slot_key IS NULL
                    OR NOT EXISTS (
                        SELECT 1 FROM cohort_schedule_versions
                        WHERE id = OLD.schedule_version_id
                          AND center_id = OLD.center_id
                          AND cohort_id = OLD.cohort_id
                          AND status = 'draft'
                    )
                    OR NOT EXISTS (
                        SELECT 1 FROM cohort_schedule_versions
                        WHERE id = NEW.schedule_version_id
                          AND center_id = NEW.center_id
                          AND cohort_id = NEW.cohort_id
                          AND status = 'draft'
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Cannot modify slots unless both old and new parent versions are matching drafts');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER cs_immutability_delete BEFORE DELETE ON cohort_schedules
                WHEN NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = OLD.schedule_version_id
                      AND center_id = OLD.center_id
                      AND cohort_id = OLD.cohort_id
                      AND status = 'draft'
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Cannot delete slots belonging to a non-draft cohort schedule version');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER ta_schedule_immutability_insert BEFORE INSERT ON teaching_assignments
                WHEN (NEW.assignment_scope = 'schedule' OR NEW.cohort_schedule_id IS NOT NULL)
                    AND NOT EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = NEW.cohort_schedule_id
                          AND cs.center_id = NEW.center_id
                          AND cs.cohort_id = NEW.cohort_id
                          AND csv.status = 'draft'
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Schedule-scoped teaching assignments can only be inserted against draft slots');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER ta_schedule_immutability_update BEFORE UPDATE ON teaching_assignments
                WHEN (
                    (OLD.assignment_scope = 'schedule' OR OLD.cohort_schedule_id IS NOT NULL)
                    AND EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = OLD.cohort_schedule_id
                          AND cs.center_id = OLD.center_id
                          AND cs.cohort_id = OLD.cohort_id
                          AND csv.status <> 'draft'
                    )
                ) OR (
                    (NEW.assignment_scope = 'schedule' OR NEW.cohort_schedule_id IS NOT NULL)
                    AND NOT EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = NEW.cohort_schedule_id
                          AND cs.center_id = NEW.center_id
                          AND cs.cohort_id = NEW.cohort_id
                          AND csv.status = 'draft'
                    )
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Schedule assignments can only target matching draft slots');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER ta_schedule_immutability_delete BEFORE DELETE ON teaching_assignments
                WHEN (OLD.assignment_scope = 'schedule' OR OLD.cohort_schedule_id IS NOT NULL)
                    AND EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = OLD.cohort_schedule_id
                          AND cs.center_id = OLD.center_id
                          AND cs.cohort_id = OLD.cohort_id
                          AND csv.status <> 'draft'
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Published schedule-scoped teaching assignments cannot be deleted');
                END"
            );

            return;
        }

        DB::unprepared(
            "CREATE TRIGGER cs_immutability_insert BEFORE INSERT ON cohort_schedules FOR EACH ROW
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = NEW.schedule_version_id
                      AND center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND status = 'draft'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Slots can only be inserted into a matching draft cohort schedule version';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER cs_immutability_update BEFORE UPDATE ON cohort_schedules FOR EACH ROW
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = OLD.schedule_version_id
                      AND center_id = OLD.center_id
                      AND cohort_id = OLD.cohort_id
                      AND status = 'draft'
                ) OR NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = NEW.schedule_version_id
                      AND center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND status = 'draft'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot modify slots unless both old and new parent versions are matching drafts';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER cs_immutability_delete BEFORE DELETE ON cohort_schedules FOR EACH ROW
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE id = OLD.schedule_version_id
                      AND center_id = OLD.center_id
                      AND cohort_id = OLD.cohort_id
                      AND status = 'draft'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot delete slots belonging to a non-draft cohort schedule version';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_schedule_immutability_insert BEFORE INSERT ON teaching_assignments FOR EACH ROW
            BEGIN
                IF (NEW.assignment_scope = 'schedule' OR NEW.cohort_schedule_id IS NOT NULL)
                    AND NOT EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = NEW.cohort_schedule_id
                          AND cs.center_id = NEW.center_id
                          AND cs.cohort_id = NEW.cohort_id
                          AND csv.status = 'draft'
                    ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Schedule-scoped teaching assignments can only be inserted against draft slots';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_schedule_immutability_update BEFORE UPDATE ON teaching_assignments FOR EACH ROW
            BEGIN
                IF (OLD.assignment_scope = 'schedule' OR OLD.cohort_schedule_id IS NOT NULL)
                    AND EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = OLD.cohort_schedule_id
                          AND cs.center_id = OLD.center_id
                          AND cs.cohort_id = OLD.cohort_id
                          AND csv.status <> 'draft'
                    ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published schedule-scoped teaching assignments are immutable';
                END IF;
                IF (NEW.assignment_scope = 'schedule' OR NEW.cohort_schedule_id IS NOT NULL)
                    AND NOT EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                           AND csv.center_id = cs.center_id
                           AND csv.cohort_id = cs.cohort_id
                        WHERE cs.id = NEW.cohort_schedule_id
                          AND cs.center_id = NEW.center_id
                          AND cs.cohort_id = NEW.cohort_id
                          AND csv.status = 'draft'
                    ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Schedule assignments can only target matching draft slots';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_schedule_immutability_delete BEFORE DELETE ON teaching_assignments FOR EACH ROW
            BEGIN
                IF (OLD.assignment_scope = 'schedule' OR OLD.cohort_schedule_id IS NOT NULL)
                    AND EXISTS (
                        SELECT 1
                        FROM cohort_schedules cs
                        INNER JOIN cohort_schedule_versions csv
                            ON csv.id = cs.schedule_version_id
                        WHERE cs.id = OLD.cohort_schedule_id
                          AND csv.status <> 'draft'
                    ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published schedule-scoped teaching assignments cannot be deleted';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_copied_source_insert BEFORE INSERT ON teaching_assignments FOR EACH ROW
            BEGIN
                IF NEW.copied_from_assignment_id IS NOT NULL
                   AND NOT EXISTS (
                        SELECT 1
                        FROM teaching_assignments source_assignment
                        WHERE source_assignment.id = NEW.copied_from_assignment_id
                          AND source_assignment.center_id = NEW.center_id
                          AND source_assignment.cohort_id = NEW.cohort_id
                          AND source_assignment.assignment_scope = 'schedule'
                          AND source_assignment.cohort_schedule_id IS NOT NULL
                   ) THEN
                    SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Copied assignment source must be a schedule assignment in the same cohort';
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_copied_source_update BEFORE UPDATE ON teaching_assignments FOR EACH ROW
            BEGIN
                IF NEW.copied_from_assignment_id IS NOT NULL
                   AND NOT EXISTS (
                        SELECT 1
                        FROM teaching_assignments source_assignment
                        WHERE source_assignment.id = NEW.copied_from_assignment_id
                          AND source_assignment.center_id = NEW.center_id
                          AND source_assignment.cohort_id = NEW.cohort_id
                          AND source_assignment.assignment_scope = 'schedule'
                          AND source_assignment.cohort_schedule_id IS NOT NULL
                   ) THEN
                    SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Copied assignment source must be a schedule assignment in the same cohort';
                END IF;
            END"
        );
    }

    private function dropImmutabilityTriggers(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS cs_immutability_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_immutability_update');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_immutability_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_schedule_immutability_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_schedule_immutability_update');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_schedule_immutability_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_copied_source_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_copied_source_update');
    }
};
