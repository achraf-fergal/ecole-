<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohort_schedule_versions', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('cohort_id');
            $table->unsignedInteger('version_number');
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('lock_version')->default(1);

            $table->string('timezone_snapshot', 64);
            $table->date('effective_from_date')->nullable();
            $table->date('effective_until_date')->nullable();
            $table->timestamp('effective_from_at_utc', 6)->nullable();
            $table->timestamp('effective_until_at_utc', 6)->nullable();

            $table->unsignedBigInteger('copied_from_version_id')->nullable();
            $table->string('create_request_key', 120)->nullable();
            $table->char('create_request_hash', 64)->nullable();

            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('published_by_user_id')->nullable();

            $table->timestamp('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by_user_id')->nullable();
            $table->string('withdraw_reason', 500)->nullable();

            $table->timestamp('discarded_at')->nullable();
            $table->unsignedBigInteger('discarded_by_user_id')->nullable();
            $table->string('discard_reason', 500)->nullable();

            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->boolean('is_baseline_backfill')->default(false);

            $table->unsignedBigInteger('active_draft_cohort_id')
                ->nullable()
                ->virtualAs("CASE WHEN status = 'draft' THEN cohort_id ELSE NULL END");

            $table->timestamps();

            $table->unique(['center_id', 'id'], 'csv_center_id_unique');
            $table->unique(['center_id', 'cohort_id', 'id'], 'csv_center_cohort_id_unique');
            $table->unique(['center_id', 'cohort_id', 'version_number'], 'csv_cohort_version_number_unique');
            $table->unique(['center_id', 'active_draft_cohort_id'], 'csv_one_draft_per_cohort_unique');
            $table->unique(['center_id', 'cohort_id', 'create_request_key'], 'csv_create_request_key_unique');

            $table->index(['center_id', 'cohort_id', 'status'], 'csv_cohort_status_idx');

            $table->foreign('center_id', 'csv_center_fk')
                ->references('id')
                ->on('centers')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'cohort_id'], 'csv_center_cohort_fk')
                ->references(['center_id', 'id'])
                ->on('cohorts')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'cohort_id', 'copied_from_version_id'], 'csv_copied_from_fk')
                ->references(['center_id', 'cohort_id', 'id'])
                ->on('cohort_schedule_versions')
                ->restrictOnDelete();

            $table->foreign('published_by_user_id', 'csv_published_by_fk')
                ->references('id')
                ->on('users');

            $table->foreign('withdrawn_by_user_id', 'csv_withdrawn_by_fk')
                ->references('id')
                ->on('users');

            $table->foreign('discarded_by_user_id', 'csv_discarded_by_fk')
                ->references('id')
                ->on('users');

            $table->foreign('created_by_user_id', 'csv_created_by_fk')
                ->references('id')
                ->on('users');
        });

        $this->installChecksAndImmutabilityTriggers();
    }

    public function down(): void
    {
        $this->dropChecksAndImmutabilityTriggers();

        Schema::dropIfExists('cohort_schedule_versions');
    }

    private function installChecksAndImmutabilityTriggers(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared(
                "CREATE TRIGGER csv_insert_check BEFORE INSERT ON cohort_schedule_versions
                WHEN NOT (
                    NEW.status IN ('draft', 'published', 'withdrawn', 'discarded')
                    AND NEW.version_number >= 1
                    AND NEW.lock_version >= 1
                    AND NEW.timezone_snapshot IS NOT NULL
                    AND (NEW.effective_until_date IS NULL OR NEW.effective_from_date IS NULL OR NEW.effective_until_date > NEW.effective_from_date)
                    AND (NEW.status <> 'published' OR (NEW.effective_from_date IS NOT NULL AND NEW.effective_from_at_utc IS NOT NULL AND NEW.timezone_snapshot IS NOT NULL))
                    AND (NEW.status <> 'withdrawn' OR (NEW.withdrawn_at IS NOT NULL AND NEW.withdrawn_by_user_id IS NOT NULL AND length(trim(NEW.withdraw_reason)) > 0))
                    AND (NEW.status <> 'discarded' OR (NEW.discarded_at IS NOT NULL AND NEW.discarded_by_user_id IS NOT NULL AND length(trim(NEW.discard_reason)) > 0))
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid cohort schedule version status, revision, or effective dates');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER csv_update_check BEFORE UPDATE ON cohort_schedule_versions
                WHEN NOT (
                    NEW.status IN ('draft', 'published', 'withdrawn', 'discarded')
                    AND NEW.version_number >= 1
                    AND NEW.lock_version >= 1
                    AND NEW.timezone_snapshot IS NOT NULL
                    AND (NEW.effective_until_date IS NULL OR NEW.effective_from_date IS NULL OR NEW.effective_until_date > NEW.effective_from_date)
                    AND (NEW.status <> 'published' OR (NEW.effective_from_date IS NOT NULL AND NEW.effective_from_at_utc IS NOT NULL AND NEW.timezone_snapshot IS NOT NULL))
                    AND (NEW.status <> 'withdrawn' OR (NEW.withdrawn_at IS NOT NULL AND NEW.withdrawn_by_user_id IS NOT NULL AND length(trim(NEW.withdraw_reason)) > 0))
                    AND (NEW.status <> 'discarded' OR (NEW.discarded_at IS NOT NULL AND NEW.discarded_by_user_id IS NOT NULL AND length(trim(NEW.discard_reason)) > 0))
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid cohort schedule version status, revision, or effective dates');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER csv_immutability_update BEFORE UPDATE ON cohort_schedule_versions
                WHEN OLD.status IN ('withdrawn', 'discarded')
                    OR (OLD.status = 'draft' AND NEW.status NOT IN ('draft', 'published', 'discarded'))
                    OR (OLD.status = 'published' AND NEW.status NOT IN ('published', 'withdrawn'))
                    OR NEW.timezone_snapshot <> OLD.timezone_snapshot
                    OR (
                        OLD.status = 'published'
                        AND (
                            NEW.status <> 'withdrawn'
                            OR OLD.effective_from_at_utc <= strftime('%Y-%m-%d %H:%M:%f', 'now')
                            OR NEW.center_id <> OLD.center_id
                            OR NEW.cohort_id <> OLD.cohort_id
                            OR NEW.version_number <> OLD.version_number
                            OR COALESCE(NEW.timezone_snapshot, '') <> COALESCE(OLD.timezone_snapshot, '')
                            OR COALESCE(NEW.effective_from_date, '') <> COALESCE(OLD.effective_from_date, '')
                            OR COALESCE(NEW.effective_until_date, '') <> COALESCE(OLD.effective_until_date, '')
                            OR COALESCE(NEW.effective_from_at_utc, '') <> COALESCE(OLD.effective_from_at_utc, '')
                            OR COALESCE(NEW.effective_until_at_utc, '') <> COALESCE(OLD.effective_until_at_utc, '')
                            OR COALESCE(NEW.copied_from_version_id, 0) <> COALESCE(OLD.copied_from_version_id, 0)
                            OR COALESCE(NEW.create_request_key, '') <> COALESCE(OLD.create_request_key, '')
                            OR COALESCE(NEW.create_request_hash, '') <> COALESCE(OLD.create_request_hash, '')
                            OR COALESCE(NEW.published_at, '') <> COALESCE(OLD.published_at, '')
                            OR COALESCE(NEW.published_by_user_id, 0) <> COALESCE(OLD.published_by_user_id, 0)
                            OR COALESCE(NEW.created_by_user_id, 0) <> COALESCE(OLD.created_by_user_id, 0)
                            OR NEW.lock_version <> OLD.lock_version
                            OR COALESCE(NEW.notes, '') <> COALESCE(OLD.notes, '')
                            OR COALESCE(NEW.created_at, '') <> COALESCE(OLD.created_at, '')
                            OR COALESCE(NEW.discarded_at, '') <> COALESCE(OLD.discarded_at, '')
                            OR COALESCE(NEW.discarded_by_user_id, 0) <> COALESCE(OLD.discarded_by_user_id, 0)
                            OR COALESCE(NEW.discard_reason, '') <> COALESCE(OLD.discard_reason, '')
                            OR NEW.is_baseline_backfill <> OLD.is_baseline_backfill
                        )
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Published or finalized cohort schedule versions are immutable');
                END"
            );

            DB::unprepared(
                "CREATE TRIGGER csv_immutability_delete BEFORE DELETE ON cohort_schedule_versions
                WHEN OLD.status IN ('published', 'withdrawn', 'discarded')
                BEGIN
                    SELECT RAISE(ABORT, 'Published or retained cohort schedule versions cannot be deleted');
                END"
            );

            return;
        }

        DB::statement(
            "ALTER TABLE cohort_schedule_versions ADD CONSTRAINT csv_status_check CHECK (status IN ('draft', 'published', 'withdrawn', 'discarded'))"
        );
        DB::statement(
            'ALTER TABLE cohort_schedule_versions ADD CONSTRAINT csv_version_number_check CHECK (version_number >= 1)'
        );
        DB::statement(
            'ALTER TABLE cohort_schedule_versions ADD CONSTRAINT csv_lock_version_check CHECK (lock_version >= 1)'
        );
        DB::statement(
            'ALTER TABLE cohort_schedule_versions ADD CONSTRAINT csv_effective_dates_check CHECK (effective_until_date IS NULL OR effective_from_date IS NULL OR effective_until_date > effective_from_date)'
        );
        DB::statement(
            "ALTER TABLE cohort_schedule_versions ADD CONSTRAINT csv_published_fields_check CHECK (status <> 'published' OR (effective_from_date IS NOT NULL AND effective_from_at_utc IS NOT NULL AND timezone_snapshot IS NOT NULL))"
        );
        DB::statement(
            "ALTER TABLE cohort_schedule_versions ADD CONSTRAINT csv_lifecycle_audit_check CHECK ((status <> 'withdrawn' OR (withdrawn_at IS NOT NULL AND withdrawn_by_user_id IS NOT NULL AND CHAR_LENGTH(TRIM(withdraw_reason)) > 0)) AND (status <> 'discarded' OR (discarded_at IS NOT NULL AND discarded_by_user_id IS NOT NULL AND CHAR_LENGTH(TRIM(discard_reason)) > 0)))"
        );

        DB::unprepared(
            "CREATE TRIGGER csv_immutability_update BEFORE UPDATE ON cohort_schedule_versions FOR EACH ROW
            BEGIN
                IF OLD.status IN ('withdrawn', 'discarded') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Finalized cohort schedule versions are immutable';
                END IF;
                IF OLD.status = 'draft' AND NEW.status NOT IN ('draft', 'published', 'discarded') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid cohort schedule version lifecycle transition';
                END IF;
                IF OLD.status = 'published' AND NEW.status NOT IN ('published', 'withdrawn') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid cohort schedule version lifecycle transition';
                END IF;
                IF NOT (NEW.timezone_snapshot <=> OLD.timezone_snapshot) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Schedule version timezone snapshot is immutable';
                END IF;
                IF OLD.status = 'published' THEN
                    IF NEW.status <> 'withdrawn'
                        OR OLD.effective_from_at_utc <= UTC_TIMESTAMP(6)
                        OR NEW.center_id <> OLD.center_id
                        OR NEW.cohort_id <> OLD.cohort_id
                        OR NEW.version_number <> OLD.version_number
                        OR NOT (NEW.timezone_snapshot <=> OLD.timezone_snapshot)
                        OR NOT (NEW.effective_from_date <=> OLD.effective_from_date)
                        OR NOT (NEW.effective_until_date <=> OLD.effective_until_date)
                        OR NOT (NEW.effective_from_at_utc <=> OLD.effective_from_at_utc)
                        OR NOT (NEW.effective_until_at_utc <=> OLD.effective_until_at_utc)
                        OR NOT (NEW.copied_from_version_id <=> OLD.copied_from_version_id)
                        OR NOT (NEW.create_request_key <=> OLD.create_request_key)
                        OR NOT (NEW.create_request_hash <=> OLD.create_request_hash)
                        OR NOT (NEW.published_at <=> OLD.published_at)
                        OR NOT (NEW.published_by_user_id <=> OLD.published_by_user_id)
                        OR NOT (NEW.created_by_user_id <=> OLD.created_by_user_id)
                        OR NEW.lock_version <> OLD.lock_version
                        OR NOT (NEW.notes <=> OLD.notes)
                        OR NOT (NEW.created_at <=> OLD.created_at)
                        OR NOT (NEW.discarded_at <=> OLD.discarded_at)
                        OR NOT (NEW.discarded_by_user_id <=> OLD.discarded_by_user_id)
                        OR NOT (NEW.discard_reason <=> OLD.discard_reason)
                        OR NEW.is_baseline_backfill <> OLD.is_baseline_backfill THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published cohort schedule versions only allow future withdrawal without mutating published fields';
                    END IF;
                END IF;
            END"
        );

        DB::unprepared(
            "CREATE TRIGGER csv_immutability_delete BEFORE DELETE ON cohort_schedule_versions FOR EACH ROW
            BEGIN
                IF OLD.status IN ('published', 'withdrawn', 'discarded') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published or retained cohort schedule versions cannot be deleted';
                END IF;
            END"
        );
    }

    private function dropChecksAndImmutabilityTriggers(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS csv_insert_check');
            DB::unprepared('DROP TRIGGER IF EXISTS csv_update_check');
            DB::unprepared('DROP TRIGGER IF EXISTS csv_immutability_update');
            DB::unprepared('DROP TRIGGER IF EXISTS csv_immutability_delete');

            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS csv_immutability_update');
        DB::unprepared('DROP TRIGGER IF EXISTS csv_immutability_delete');
        DB::statement('ALTER TABLE cohort_schedule_versions DROP CHECK csv_lifecycle_audit_check');
    }
};
