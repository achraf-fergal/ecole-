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

            $table->unique(['center_id', 'id'], 'ta_center_id_unique');

            if (! $sqlite) {
                $table->foreign(['center_id', 'copied_from_assignment_id'], 'ta_copied_from_fk')
                    ->references(['center_id', 'id'])
                    ->on('teaching_assignments')
                    ->restrictOnDelete();
            }
        });

        if ($sqlite) {
            $this->installSqliteCompositeForeignKeyTriggers();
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
            }
            $table->dropUnique('ta_center_id_unique');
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
                AND NOT EXISTS (
                    SELECT 1 FROM teaching_assignments
                    WHERE center_id = NEW.center_id
                      AND id = NEW.copied_from_assignment_id
                )
            BEGIN
                SELECT RAISE(ABORT, 'Invalid teaching_assignments copied_from_assignment_id reference');
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER ta_copied_fk_update_check BEFORE UPDATE ON teaching_assignments
            WHEN NEW.copied_from_assignment_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM teaching_assignments
                    WHERE center_id = NEW.center_id
                      AND id = NEW.copied_from_assignment_id
                )
            BEGIN
                SELECT RAISE(ABORT, 'Invalid teaching_assignments copied_from_assignment_id reference');
            END"
        );
    }

    private function dropSqliteCompositeForeignKeyTriggers(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS cs_fk_insert_check');
        DB::unprepared('DROP TRIGGER IF EXISTS cs_fk_update_check');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_copied_fk_insert_check');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_copied_fk_update_check');
    }
};
