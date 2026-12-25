<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cohort_schedules', function (Blueprint $table): void {
            $table->string('delivery_mode', 20)->default('in_person')->after('location_label');
        });
    }

    public function down(): void
    {
        Schema::table('cohort_schedules', function (Blueprint $table): void {
            $table->dropColumn('delivery_mode');
        });
    }
};
