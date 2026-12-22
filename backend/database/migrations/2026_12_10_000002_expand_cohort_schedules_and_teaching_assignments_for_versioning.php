<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';

        Schema::table('cohort_schedules', function (Blueprint $table) use ($sqlite): void {
            $table->unsignedBigInteger('schedule_version_id')->nullable()->after('cohort_id');
            $table->char('slot_key', 36)->nullable()->after('schedule_version_id');
            $table->unsignedBigInteger('copied_from_schedule_id')->nullable()->after('slot_key');

            $table->unique(
                ['center_id', 'cohort_id', 'schedule_version_id', 'day_of_week', 'start_time'],
                'cs_version_slot_unique'
            );

            $table->unique(
                ['center_id', 'schedule_version_id', 'slot_key'],
                'cs_version_slot_key_unique'
            );

            if (! $sqlite) {
                $table->foreign(['center_id', 'cohort_id', 'schedule_version_id'], 'cs_version_fk')
                    ->references(['center_id', 'cohort_id', 'id'])
                    ->on('cohort_schedule_versions')
                    ->restrictOnDelete();

                $table->foreign(['center_id', 'cohort_id', 'copied_from_schedule_id'], 'cs_copied_from_fk')
                    ->references(['center_id', 'cohort_id', 'id'])
                    ->on('cohort_schedules')
                    ->restrictOnDelete();
            }
        });

        Schema::table('teaching_assignments', function (Blueprint $table) use ($sqlite): void {
            $table->unsignedBigInteger('copied_from_assignment_id')->nullable()->after('cohort_schedule_id');

            $table->unique(['center_id', 'cohort_id', 'id'], 'ta_center_cohort_id_unique');

            if (! $sqlite) {
                $table->foreign(['center_id', 'cohort_id', 'copied_from_assignment_id'], 'ta_copied_from_fk')
                    ->references(['center_id', 'cohort_id', 'id'])
                    ->on('teaching_assignments')
                    ->restrictOnDelete();
            }
        });

        if ($sqlite) {
            $this->installSqliteCompositeForeignKeyTriggers();
        } else {
            DB::statement("ALTER TABLE teaching_assignments ADD CONSTRAINT ta_copied_scope_check CHECK (copied_from_assignment_id IS NULL OR (cohort_id IS NOT NULL AND assignment_scope = 'schedule'))");
        }
    }

    public function down(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';

        if ($sqlite) {
            $this->dropSqliteCompositeForeignKeyTriggers();
        }

        Schema::table('teaching_assignments', function (Blueprint $table) use ($sqlite): void {
            if (! $sqlite) {
                $table->dropForeign('ta_copied_from_fk');
                DB::statement('ALTER TABLE teaching_assignments DROP CHECK ta_copied_scope_check');
            }
            $table->dropUnique('ta_center_cohort_id_unique');
            $table->dropColumn('copied_from_assignment_id');
        });

        Schema::table('cohort_schedules', function (Blueprint $table) use ($sqlite): void {
            if (! $sqlite) {
                $table->dropForeign('cs_copied_from_fk');
                $table->dropForeign('cs_version_fk');
            }
            $table->dropUnique('cs_version_slot_key_unique');
            $table->dropUnique('cs_version_slot_unique');
            $table->dropColumn(['copied_from_schedule_id', 'slot_key', 'schedule_version_id']);
        });
    }

    private function installSqliteCompositeForeignKeyTriggers(): void
    {
        DB::unprepared(
            "CREATE TRIGGER cs_fk_insert_check BEFORE INSERT ON cohort_schedules
            WHEN (
                NEW.schedule_version_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND id = NEW.schedule_version_id
                )
            ) OR (
                NEW.copied_from_schedule_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM cohort_schedules
                    WHERE center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND id = NEW.copied_from_schedule_id
                )
            )
            BEGIN
                SELECT RAISE(ABORT, 'Invalid cohort_schedules composite foreign key reference');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER cs_fk_update_check BEFORE UPDATE ON cohort_schedules
            WHEN (
                NEW.schedule_version_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM cohort_schedule_versions
                    WHERE center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND id = NEW.schedule_version_id
                )
            ) OR (
                NEW.copied_from_schedule_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM cohort_schedules
                    WHERE center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND id = NEW.copied_from_schedule_id
                )
            )
            BEGIN
                SELECT RAISE(ABORT, 'Invalid cohort_schedules composite foreign key reference');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_copied_fk_insert_check BEFORE INSERT ON teaching_assignments
            WHEN NEW.copied_from_assignment_id IS NOT NULL
                AND (
                    NEW.cohort_id IS NULL
                    OR NEW.assignment_scope <> 'schedule'
                    OR NOT EXISTS (
                    SELECT 1 FROM teaching_assignments
                    WHERE center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND id = NEW.copied_from_assignment_id
                      AND assignment_scope = 'schedule'
                      AND cohort_schedule_id IS NOT NULL
                    )
                )
            BEGIN
                SELECT RAISE(ABORT, 'Copied assignments must reference a schedule assignment in the same cohort');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_copied_fk_update_check BEFORE UPDATE ON teaching_assignments
            WHEN NEW.copied_from_assignment_id IS NOT NULL
                AND (
                    NEW.cohort_id IS NULL
                    OR NEW.assignment_scope <> 'schedule'
                    OR NOT EXISTS (
                    SELECT 1 FROM teaching_assignments
                    WHERE center_id = NEW.center_id
                      AND cohort_id = NEW.cohort_id
                      AND id = NEW.copied_from_assignment_id
                      AND assignment_scope = 'schedule'
                      AND cohort_schedule_id IS NOT NULL
                    )
                )
            BEGIN
                SELECT RAISE(ABORT, 'Copied assignments must reference a schedule assignment in the same cohort');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER csv_restrict_delete_children BEFORE DELETE ON cohort_schedule_versions
            WHEN EXISTS (
                SELECT 1 FROM cohort_schedules
                WHERE center_id = OLD.center_id
                  AND cohort_id = OLD.cohort_id
                  AND schedule_version_id = OLD.id
            )
            BEGIN
                SELECT RAISE(ABORT, 'Cannot delete schedule version with child slots');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER cs_restrict_delete_references BEFORE DELETE ON cohort_schedules
            WHEN EXISTS (
                SELECT 1 FROM cohort_schedules child
                WHERE child.center_id = OLD.center_id
                  AND child.cohort_id = OLD.cohort_id
                  AND child.copied_from_schedule_id = OLD.id
            )
            BEGIN
                SELECT RAISE(ABORT, 'Cannot delete a slot referenced by another slot');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_restrict_delete_references BEFORE DELETE ON teaching_assignments
            WHEN EXISTS (
                SELECT 1 FROM teaching_assignments child
                WHERE child.center_id = OLD.center_id
                  AND child.cohort_id = OLD.cohort_id
                  AND child.copied_from_assignment_id = OLD.id
            )
            BEGIN
                SELECT RAISE(ABORT, 'Cannot delete an assignment referenced by copied history');
            END"
        );
    }

    private function dropSqliteCompositeForeignKeyTriggers(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS cs_fk_insert_check');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_fk_update_check');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_copied_fk_insert_check');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_copied_fk_update_check');
        DB::unprepared('DROP TRIGGER IF EXISTS csv_restrict_delete_children');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_restrict_delete_references');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_restrict_delete_references');
    }
};
