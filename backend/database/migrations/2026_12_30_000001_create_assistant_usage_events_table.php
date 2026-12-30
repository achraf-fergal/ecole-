<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only ledger of paid/free-tier AI usage (agent calls,
     * single-shot generations, embeddings). AssistantQuotaManager
     * counts rows in rolling windows to stay under provider limits;
     * rows are cheap (at most a few hundred per day) and can be pruned
     * by date at any time.
     */
    public function up(): void
    {
        Schema::create('assistant_usage_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id')->nullable();
            $table->string('kind', 40);
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('units')->default(1);
            $table->timestamps();

            $table->index(['kind', 'created_at'], 'assistant_usage_kind_created_idx');
            $table->index(['center_id', 'kind', 'created_at'], 'assistant_usage_center_kind_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_usage_events');
    }
};
