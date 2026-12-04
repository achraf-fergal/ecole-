<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_activities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->string('type', 40);
            $table->text('body')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('center_id', 'lead_activities_center_fk')
                ->references('id')
                ->on('centers')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'lead_id'], 'lead_activities_lead_fk')
                ->references(['center_id', 'id'])
                ->on('leads')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'actor_user_id'], 'lead_activities_actor_fk')
                ->references(['center_id', 'user_id'])
                ->on('center_user')
                ->restrictOnDelete();

            $table->index(
                ['center_id', 'lead_id', 'created_at', 'id'],
                'lead_activities_lead_timeline_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_activities');
    }
};
