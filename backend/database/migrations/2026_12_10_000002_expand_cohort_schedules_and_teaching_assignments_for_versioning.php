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
    }

    public function down(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';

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
};
