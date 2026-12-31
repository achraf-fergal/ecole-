<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->date('starts_on')->nullable()->after('duration_hours');
            $table->date('ends_on')->nullable()->after('starts_on');
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement(
                "CREATE TRIGGER courses_period_dates_insert_check BEFORE INSERT ON courses WHEN NEW.ends_on IS NOT NULL AND NEW.starts_on IS NOT NULL AND NEW.ends_on < NEW.starts_on BEGIN SELECT RAISE(ABORT, 'Course ends_on must be on or after starts_on'); END"
            );
            DB::statement(
                "CREATE TRIGGER courses_period_dates_update_check BEFORE UPDATE OF starts_on, ends_on ON courses WHEN NEW.ends_on IS NOT NULL AND NEW.starts_on IS NOT NULL AND NEW.ends_on < NEW.starts_on BEGIN SELECT RAISE(ABORT, 'Course ends_on must be on or after starts_on'); END"
            );
        } else {
            DB::statement(
                'ALTER TABLE courses ADD CONSTRAINT courses_period_dates_check CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)'
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS courses_period_dates_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS courses_period_dates_update_check');
        } else {
            DB::statement('ALTER TABLE courses DROP CHECK courses_period_dates_check');
        }

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn(['starts_on', 'ends_on']);
        });
    }
};
