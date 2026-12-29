<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table): void {
            $table->char('public_token_hash', 64)->nullable()->after('public_id');
            $table->unique('public_token_hash', 'assistant_conversations_public_token_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table): void {
            $table->dropUnique('assistant_conversations_public_token_hash_unique');
            $table->dropColumn('public_token_hash');
        });
    }
};
