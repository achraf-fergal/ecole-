<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_ai_usages', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32)->default('gemini');
            $table->string('model', 120);
            $table->string('operation', 40)->default('generate');
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('status', 24);
            $table->string('error_category', 40)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['model', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_ai_usages');
    }
};
