<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('placement_tests', function (Blueprint $table): void {
            $table->unsignedInteger('blueprint_version')->default(1)->after('scoring_rules_snapshot');
            $table->boolean('blueprint_approved')->default(false)->after('blueprint_version');
            $table->json('blueprint_snapshot')->nullable()->after('blueprint_approved');
        });

        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->unsignedInteger('placement_blueprint_version')->nullable()->after('placement_scoring_rules_snapshot');
            $table->json('placement_blueprint_snapshot')->nullable()->after('placement_blueprint_version');
        });

        Schema::table('placement_test_results', function (Blueprint $table): void {
            $table->unsignedInteger('blueprint_version')->nullable()->after('scoring_version');
            $table->json('blueprint_snapshot')->nullable()->after('blueprint_version');
            $table->string('review_status', 32)->default('pending')->change();
        });

        $unapprovedExerciseIds = DB::table('placement_tests')
            ->where('blueprint_approved', false)
            ->pluck('exercise_id');
        DB::table('placement_tests')->where('blueprint_approved', false)->update(['status' => 'draft']);
        if ($unapprovedExerciseIds->isNotEmpty()) {
            DB::table('exercises')->whereIn('id', $unapprovedExerciseIds)->update(['status' => 'draft', 'enabled' => false, 'published_at' => null]);
        }
    }

    public function down(): void
    {
        Schema::table('placement_test_results', function (Blueprint $table): void {
            $table->dropColumn(['blueprint_version', 'blueprint_snapshot']);
        });

        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->dropColumn(['placement_blueprint_version', 'placement_blueprint_snapshot']);
        });

        Schema::table('placement_tests', function (Blueprint $table): void {
            $table->dropColumn(['blueprint_version', 'blueprint_approved', 'blueprint_snapshot']);
        });
    }
};
