<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('center_faqs', function (Blueprint $table): void {
            $table->string('index_status', 20)->default('not_indexed')->after('status');
            $table->string('content_hash', 64)->nullable()->after('index_status');
            $table->string('embedding_model', 120)->nullable()->after('content_hash');
            $table->unsignedSmallInteger('embedding_dimension')->nullable()->after('embedding_model');
            $table->timestamp('indexed_at')->nullable()->after('embedding_dimension');
            $table->string('indexing_error', 40)->nullable()->after('indexed_at');
            $table->index(['center_id', 'index_status'], 'center_faqs_index_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('center_faqs', function (Blueprint $table): void {
            $table->dropIndex('center_faqs_index_status_idx');
            $table->dropColumn(['index_status', 'content_hash', 'embedding_model', 'embedding_dimension', 'indexed_at', 'indexing_error']);
        });
    }
};
