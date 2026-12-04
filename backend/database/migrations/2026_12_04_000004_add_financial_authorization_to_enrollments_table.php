<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->timestamp('financial_confirmed_at')->nullable()->after('end_at');
            $table->unsignedBigInteger('financial_confirmed_by_user_id')->nullable()->after('financial_confirmed_at');
            $table->string('financial_authorization_note', 500)->nullable()->after('financial_confirmed_by_user_id');

            $table->foreign(['center_id', 'financial_confirmed_by_user_id'], 'enrollments_fin_confirmed_by_fk')
                ->references(['center_id', 'user_id'])
                ->on('center_user')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $sqlite = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite';

        Schema::table('enrollments', function (Blueprint $table) use ($sqlite): void {
            if (! $sqlite) {
                $table->dropForeign('enrollments_fin_confirmed_by_fk');
            }
            $table->dropColumn([
                'financial_confirmed_at',
                'financial_confirmed_by_user_id',
                'financial_authorization_note',
            ]);
        });
    }
};
