<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropForeign('enr_monthly_billing_actor_fk');
            $table->dropIndex('enr_monthly_billing_actor_fk');
            $table->foreign('monthly_billing_activated_by_user_id', 'enr_monthly_billing_actor_fk')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('enrollment_payments', function (Blueprint $table): void {
            $table->dropForeign('enr_payments_recorded_by_fk');
            $table->dropForeign('enr_payments_voided_by_fk');
            $table->dropIndex('enr_payments_recorded_by_fk');
            $table->dropIndex('enr_payments_voided_by_fk');
            $table->foreign('recorded_by_user_id', 'enr_payments_recorded_by_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('voided_by_user_id', 'enr_payments_voided_by_fk')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        $missingMembership = DB::table('enrollments')
            ->whereNotNull('monthly_billing_activated_by_user_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('center_user')
                    ->whereColumn('center_user.center_id', 'enrollments.center_id')
                    ->whereColumn('center_user.user_id', 'enrollments.monthly_billing_activated_by_user_id');
            })
            ->exists();

        foreach (['recorded_by_user_id', 'voided_by_user_id'] as $column) {
            $missingMembership = $missingMembership || DB::table('enrollment_payments')
                ->whereNotNull($column)
                ->whereNotExists(function ($query) use ($column): void {
                    $query->selectRaw('1')->from('center_user')
                        ->whereColumn('center_user.center_id', 'enrollment_payments.center_id')
                        ->whereColumn('center_user.user_id', "enrollment_payments.{$column}");
                })
                ->exists();
        }

        if ($missingMembership) {
            throw new RuntimeException('Cannot restore center membership actor constraints while platform administrator billing records exist.');
        }

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropForeign('enr_monthly_billing_actor_fk');
            $table->foreign(['center_id', 'monthly_billing_activated_by_user_id'], 'enr_monthly_billing_actor_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::table('enrollment_payments', function (Blueprint $table): void {
            $table->dropForeign('enr_payments_recorded_by_fk');
            $table->dropForeign('enr_payments_voided_by_fk');
            $table->foreign(['center_id', 'recorded_by_user_id'], 'enr_payments_recorded_by_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
            $table->foreign(['center_id', 'voided_by_user_id'], 'enr_payments_voided_by_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });
    }
};
