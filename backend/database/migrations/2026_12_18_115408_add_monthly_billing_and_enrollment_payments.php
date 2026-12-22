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
            $table->boolean('monthly_billing_enabled')->default(false);
            $table->decimal('monthly_fee_amount', 12, 2)->nullable();
        });

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->boolean('monthly_billing_enabled_snapshot')->default(false);
            $table->decimal('monthly_fee_amount_snapshot', 12, 2)->nullable();
            $table->char('monthly_fee_currency_snapshot', 3)->nullable();
            $table->date('billing_anchor_date')->nullable();
            $table->timestamp('monthly_billing_activated_at')->nullable();
            $table->unsignedBigInteger('monthly_billing_activated_by_user_id')->nullable();
            $table->unsignedBigInteger('billing_origin_enrollment_id')->nullable();

            $table->foreign(
                ['center_id', 'monthly_billing_activated_by_user_id'],
                'enr_monthly_billing_actor_fk'
            )->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
            $table->foreign(
                ['center_id', 'billing_origin_enrollment_id'],
                'enr_billing_origin_fk'
            )->references(['center_id', 'id'])->on('enrollments')->restrictOnDelete();
            $table->index(['center_id', 'billing_origin_enrollment_id'], 'enr_billing_origin_idx');
        });

        Schema::create('enrollment_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3);
            $table->unsignedInteger('months_covered');
            $table->date('coverage_from');
            $table->date('coverage_until');
            $table->timestamp('paid_at');
            $table->string('payment_method', 100);
            $table->string('reference', 255)->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('recorded_by_user_id');
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by_user_id')->nullable();
            $table->string('void_reason', 1000)->nullable();
            $table->string('idempotency_key', 120);
            $table->char('request_hash', 64);
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'enr_payments_center_id_unique');
            $table->unique(['center_id', 'idempotency_key'], 'enr_payments_idempotency_unique');
            $table->index(['center_id', 'enrollment_id', 'paid_at'], 'enr_payments_history_idx');

            $table->foreign(['center_id', 'enrollment_id'], 'enr_payments_enrollment_fk')
                ->references(['center_id', 'id'])->on('enrollments')->restrictOnDelete();
            $table->foreign(['center_id', 'recorded_by_user_id'], 'enr_payments_recorded_by_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
            $table->foreign(['center_id', 'voided_by_user_id'], 'enr_payments_voided_by_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        $this->installIntegrityRules();
    }

    public function down(): void
    {
        $this->dropIntegrityRules();
        Schema::dropIfExists('enrollment_payments');

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropForeign('enr_monthly_billing_actor_fk');
            $table->dropForeign('enr_billing_origin_fk');
            $table->dropIndex('enr_billing_origin_idx');
            $table->dropColumn([
                'monthly_billing_enabled_snapshot',
                'monthly_fee_amount_snapshot',
                'monthly_fee_currency_snapshot',
                'billing_anchor_date',
                'monthly_billing_activated_at',
                'monthly_billing_activated_by_user_id',
                'billing_origin_enrollment_id',
            ]);
        });

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn(['monthly_billing_enabled', 'monthly_fee_amount']);
        });
    }

    private function installIntegrityRules(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER courses_monthly_billing_insert_check BEFORE INSERT ON courses
                WHEN (NEW.monthly_billing_enabled = 1 AND (NEW.study_format NOT IN ('in_person', 'hybrid') OR NEW.monthly_fee_amount IS NULL OR NEW.monthly_fee_amount <= 0))
                    OR (NEW.monthly_fee_amount IS NOT NULL AND NEW.monthly_fee_amount <= 0)
                BEGIN SELECT RAISE(ABORT, 'Invalid monthly billing course settings.'); END");
            DB::unprepared("CREATE TRIGGER courses_monthly_billing_update_check BEFORE UPDATE OF monthly_billing_enabled, monthly_fee_amount, study_format ON courses
                WHEN (NEW.monthly_billing_enabled = 1 AND (NEW.study_format NOT IN ('in_person', 'hybrid') OR NEW.monthly_fee_amount IS NULL OR NEW.monthly_fee_amount <= 0))
                    OR (NEW.monthly_fee_amount IS NOT NULL AND NEW.monthly_fee_amount <= 0)
                BEGIN SELECT RAISE(ABORT, 'Invalid monthly billing course settings.'); END");
            DB::unprepared("CREATE TRIGGER enrollments_monthly_billing_insert_check BEFORE INSERT ON enrollments
                WHEN NOT ((NEW.monthly_billing_enabled_snapshot = 0 AND NEW.monthly_fee_amount_snapshot IS NULL AND NEW.monthly_fee_currency_snapshot IS NULL AND NEW.billing_anchor_date IS NULL AND NEW.monthly_billing_activated_at IS NULL AND NEW.monthly_billing_activated_by_user_id IS NULL)
                    OR (NEW.monthly_billing_enabled_snapshot = 1 AND NEW.monthly_fee_amount_snapshot > 0 AND NEW.monthly_fee_currency_snapshot IS NOT NULL AND NEW.billing_anchor_date IS NOT NULL AND NEW.monthly_billing_activated_at IS NOT NULL AND NEW.monthly_billing_activated_by_user_id IS NOT NULL))
                BEGIN SELECT RAISE(ABORT, 'Invalid enrollment monthly billing snapshot.'); END");
            DB::unprepared("CREATE TRIGGER enrollments_monthly_billing_update_check BEFORE UPDATE ON enrollments
                WHEN NOT ((NEW.monthly_billing_enabled_snapshot = 0 AND NEW.monthly_fee_amount_snapshot IS NULL AND NEW.monthly_fee_currency_snapshot IS NULL AND NEW.billing_anchor_date IS NULL AND NEW.monthly_billing_activated_at IS NULL AND NEW.monthly_billing_activated_by_user_id IS NULL)
                    OR (NEW.monthly_billing_enabled_snapshot = 1 AND NEW.monthly_fee_amount_snapshot > 0 AND NEW.monthly_fee_currency_snapshot IS NOT NULL AND NEW.billing_anchor_date IS NOT NULL AND NEW.monthly_billing_activated_at IS NOT NULL AND NEW.monthly_billing_activated_by_user_id IS NOT NULL))
                    OR (NEW.billing_origin_enrollment_id = NEW.id)
                BEGIN SELECT RAISE(ABORT, 'Invalid enrollment monthly billing snapshot or origin.'); END");
            DB::unprepared("CREATE TRIGGER enrollments_monthly_billing_immutable BEFORE UPDATE ON enrollments
                WHEN (OLD.monthly_billing_enabled_snapshot = 1 AND (
                        NEW.monthly_billing_enabled_snapshot IS NOT OLD.monthly_billing_enabled_snapshot
                        OR NEW.monthly_fee_amount_snapshot IS NOT OLD.monthly_fee_amount_snapshot
                        OR NEW.monthly_fee_currency_snapshot IS NOT OLD.monthly_fee_currency_snapshot
                        OR NEW.billing_anchor_date IS NOT OLD.billing_anchor_date
                        OR NEW.monthly_billing_activated_at IS NOT OLD.monthly_billing_activated_at
                        OR NEW.monthly_billing_activated_by_user_id IS NOT OLD.monthly_billing_activated_by_user_id))
                    OR (OLD.billing_origin_enrollment_id IS NOT NULL AND NEW.billing_origin_enrollment_id IS NOT OLD.billing_origin_enrollment_id)
                BEGIN SELECT RAISE(ABORT, 'Enrollment billing snapshots and origins are immutable.'); END");
            DB::unprepared("CREATE TRIGGER enrollment_payments_insert_check BEFORE INSERT ON enrollment_payments
                WHEN NEW.amount <= 0 OR NEW.months_covered <= 0 OR NEW.coverage_until <= NEW.coverage_from
                    OR NOT ((NEW.voided_at IS NULL AND NEW.voided_by_user_id IS NULL AND NEW.void_reason IS NULL)
                        OR (NEW.voided_at IS NOT NULL AND NEW.voided_by_user_id IS NOT NULL AND NEW.void_reason IS NOT NULL AND length(trim(NEW.void_reason)) > 0))
                BEGIN SELECT RAISE(ABORT, 'Invalid enrollment payment amount, coverage, or void audit.'); END");
            DB::unprepared("CREATE TRIGGER enrollment_payments_immutable_update BEFORE UPDATE ON enrollment_payments
                WHEN NEW.center_id <> OLD.center_id OR NEW.enrollment_id <> OLD.enrollment_id OR NEW.amount <> OLD.amount
                    OR NEW.currency <> OLD.currency OR NEW.months_covered <> OLD.months_covered
                    OR NEW.coverage_from <> OLD.coverage_from OR NEW.coverage_until <> OLD.coverage_until
                    OR NEW.paid_at <> OLD.paid_at OR NEW.payment_method <> OLD.payment_method
                    OR NEW.reference IS NOT OLD.reference OR NEW.note IS NOT OLD.note
                    OR NEW.recorded_by_user_id <> OLD.recorded_by_user_id
                    OR NEW.idempotency_key <> OLD.idempotency_key OR NEW.request_hash <> OLD.request_hash
                    OR NEW.created_at <> OLD.created_at
                    OR (OLD.voided_at IS NOT NULL AND (NEW.voided_at IS NOT OLD.voided_at OR NEW.voided_by_user_id IS NOT OLD.voided_by_user_id OR NEW.void_reason IS NOT OLD.void_reason))
                    OR (OLD.voided_at IS NULL AND NEW.voided_at IS NULL AND (NEW.voided_by_user_id IS NOT NULL OR NEW.void_reason IS NOT NULL))
                    OR (OLD.voided_at IS NULL AND NEW.voided_at IS NOT NULL AND (NEW.voided_by_user_id IS NULL OR NEW.void_reason IS NULL OR length(trim(NEW.void_reason)) = 0))
                BEGIN SELECT RAISE(ABORT, 'Enrollment payment content is immutable; use the void lifecycle.'); END");
            DB::unprepared("CREATE TRIGGER enrollment_payments_immutable_delete BEFORE DELETE ON enrollment_payments
                BEGIN SELECT RAISE(ABORT, 'Enrollment payments cannot be deleted.'); END");

            return;
        }

        DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_monthly_billing_check CHECK (
            (monthly_fee_amount IS NULL OR monthly_fee_amount > 0)
            AND (monthly_billing_enabled = 0 OR (study_format IN ('in_person', 'hybrid') AND monthly_fee_amount IS NOT NULL))
        )");
        DB::statement('ALTER TABLE enrollments ADD CONSTRAINT enrollments_monthly_billing_snapshot_check CHECK (
            (monthly_billing_enabled_snapshot = 0 AND monthly_fee_amount_snapshot IS NULL AND monthly_fee_currency_snapshot IS NULL AND billing_anchor_date IS NULL AND monthly_billing_activated_at IS NULL AND monthly_billing_activated_by_user_id IS NULL)
            OR (monthly_billing_enabled_snapshot = 1 AND monthly_fee_amount_snapshot > 0 AND monthly_fee_currency_snapshot IS NOT NULL AND billing_anchor_date IS NOT NULL AND monthly_billing_activated_at IS NOT NULL AND monthly_billing_activated_by_user_id IS NOT NULL)
        )');
        DB::statement('ALTER TABLE enrollment_payments ADD CONSTRAINT enrollment_payments_amount_check CHECK (amount > 0 AND months_covered > 0)');
        DB::statement('ALTER TABLE enrollment_payments ADD CONSTRAINT enrollment_payments_coverage_check CHECK (coverage_until > coverage_from)');
        DB::statement('ALTER TABLE enrollment_payments ADD CONSTRAINT enrollment_payments_void_audit_check CHECK ((voided_at IS NULL AND voided_by_user_id IS NULL AND void_reason IS NULL) OR (voided_at IS NOT NULL AND voided_by_user_id IS NOT NULL AND CHAR_LENGTH(TRIM(void_reason)) > 0))');

        DB::unprepared("CREATE TRIGGER enrollment_payments_immutable_update BEFORE UPDATE ON enrollment_payments FOR EACH ROW
            BEGIN
                IF NOT (
                    (NEW.center_id <=> OLD.center_id)
                    AND (NEW.enrollment_id <=> OLD.enrollment_id)
                    AND (NEW.amount <=> OLD.amount)
                    AND (NEW.currency <=> OLD.currency)
                    AND (NEW.months_covered <=> OLD.months_covered)
                    AND (NEW.coverage_from <=> OLD.coverage_from)
                    AND (NEW.coverage_until <=> OLD.coverage_until)
                    AND (NEW.paid_at <=> OLD.paid_at)
                    AND (NEW.payment_method <=> OLD.payment_method)
                    AND (NEW.reference <=> OLD.reference)
                    AND (NEW.note <=> OLD.note)
                    AND (NEW.recorded_by_user_id <=> OLD.recorded_by_user_id)
                    AND (NEW.idempotency_key <=> OLD.idempotency_key)
                    AND (NEW.request_hash <=> OLD.request_hash)
                    AND (NEW.created_at <=> OLD.created_at)
                    AND (
                        (OLD.voided_at IS NULL AND OLD.voided_by_user_id IS NULL AND OLD.void_reason IS NULL
                            AND NEW.voided_at IS NOT NULL AND NEW.voided_by_user_id IS NOT NULL AND CHAR_LENGTH(TRIM(NEW.void_reason)) > 0)
                        OR (OLD.voided_at IS NOT NULL AND NEW.voided_at <=> OLD.voided_at AND NEW.voided_by_user_id <=> OLD.voided_by_user_id AND NEW.void_reason <=> OLD.void_reason)
                    )
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Enrollment payment content is immutable; use the void lifecycle.';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER enrollments_monthly_billing_immutable BEFORE UPDATE ON enrollments FOR EACH ROW
            BEGIN
                IF NEW.billing_origin_enrollment_id = NEW.id OR (OLD.monthly_billing_enabled_snapshot = 1 AND NOT (
                    NEW.monthly_billing_enabled_snapshot <=> OLD.monthly_billing_enabled_snapshot
                    AND NEW.monthly_fee_amount_snapshot <=> OLD.monthly_fee_amount_snapshot
                    AND NEW.monthly_fee_currency_snapshot <=> OLD.monthly_fee_currency_snapshot
                    AND NEW.billing_anchor_date <=> OLD.billing_anchor_date
                    AND NEW.monthly_billing_activated_at <=> OLD.monthly_billing_activated_at
                    AND NEW.monthly_billing_activated_by_user_id <=> OLD.monthly_billing_activated_by_user_id
                )) OR (OLD.billing_origin_enrollment_id IS NOT NULL AND NOT (NEW.billing_origin_enrollment_id <=> OLD.billing_origin_enrollment_id)) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Enrollment billing snapshots and origins are immutable.';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER enrollments_billing_origin_insert_check BEFORE INSERT ON enrollments FOR EACH ROW
            BEGIN
                IF NEW.billing_origin_enrollment_id IS NOT NULL AND NEW.billing_origin_enrollment_id = NEW.id THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An enrollment cannot be its own billing origin.';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER enrollment_payments_immutable_delete BEFORE DELETE ON enrollment_payments FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Enrollment payments cannot be deleted.';
            END");
    }

    private function dropIntegrityRules(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            foreach ([
                'courses_monthly_billing_insert_check',
                'courses_monthly_billing_update_check',
                'enrollments_monthly_billing_insert_check',
                'enrollments_monthly_billing_update_check',
                'enrollments_monthly_billing_immutable',
                'enrollment_payments_insert_check',
                'enrollment_payments_immutable_update',
                'enrollment_payments_immutable_delete',
            ] as $trigger) {
                DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
            }

            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS enrollment_payments_immutable_update');
        DB::statement('DROP TRIGGER IF EXISTS enrollment_payments_immutable_delete');
        DB::statement('DROP TRIGGER IF EXISTS enrollments_monthly_billing_immutable');
        DB::statement('DROP TRIGGER IF EXISTS enrollments_billing_origin_insert_check');
        DB::statement('ALTER TABLE enrollment_payments DROP CHECK enrollment_payments_amount_check');
        DB::statement('ALTER TABLE enrollment_payments DROP CHECK enrollment_payments_coverage_check');
        DB::statement('ALTER TABLE enrollment_payments DROP CHECK enrollment_payments_void_audit_check');
        DB::statement('ALTER TABLE enrollments DROP CHECK enrollments_monthly_billing_snapshot_check');
        DB::statement('ALTER TABLE courses DROP CHECK courses_monthly_billing_check');
    }
};
