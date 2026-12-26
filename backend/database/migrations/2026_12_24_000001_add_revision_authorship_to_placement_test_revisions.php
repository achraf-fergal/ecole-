<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('placement_test_revisions', function (Blueprint $table): void {
            // Older revisions did not persist editor identity. Require a new
            // draft save before an un-attributed legacy draft can be approved.
            $table->unsignedBigInteger('created_by_user_id')->nullable()->after('placement_test_id');
            $table->foreign(['center_id', 'created_by_user_id'], 'placement_revision_author_membership_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('placement_test_revisions', function (Blueprint $table): void {
            $table->dropForeign('placement_revision_author_membership_fk');
            $table->dropColumn('created_by_user_id');
        });
    }
};
