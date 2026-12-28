<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('placement_test_assignments', function (Blueprint $table): void {
            // Nullable fields preserve historical revision-inherited assignments.
            // New grants through the access dashboard require all three policy values.
            $table->unsignedSmallInteger('max_attempts')->nullable()->after('assigned_at');
            $table->timestamp('access_starts_at')->nullable()->after('max_attempts');
            $table->timestamp('access_ends_at')->nullable()->after('access_starts_at');
            $table->timestamp('revoked_at')->nullable()->after('access_ends_at');
            $table->unsignedBigInteger('revoked_by_user_id')->nullable()->after('revoked_at');
            $table->foreign(['center_id', 'revoked_by_user_id'], 'placement_assignments_revoker_membership_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
            $table->index(['center_id', 'placement_test_id', 'revoked_at'], 'placement_assignments_access_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('placement_test_assignments', function (Blueprint $table): void {
            $table->dropForeign('placement_assignments_revoker_membership_fk');
            $table->dropIndex('placement_assignments_access_status_index');
            $table->dropColumn(['max_attempts', 'access_starts_at', 'access_ends_at', 'revoked_at', 'revoked_by_user_id']);
        });
    }
};
