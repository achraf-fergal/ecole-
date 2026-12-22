<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_student_invitations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('invited_by_user_id');
            $table->string('email', 254);
            $table->string('token_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedBigInteger('accepted_user_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique('token_hash', 'lsi_token_hash_unique');

            $table->foreign('center_id', 'lsi_center_fk')
                ->references('id')
                ->on('centers')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'lead_id'], 'lsi_lead_fk')
                ->references(['center_id', 'id'])
                ->on('leads')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'invited_by_user_id'], 'lsi_invited_by_fk')
                ->references(['center_id', 'user_id'])
                ->on('center_user')
                ->restrictOnDelete();

            $table->foreign('accepted_user_id', 'lsi_accepted_user_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->index(
                ['center_id', 'lead_id', 'created_at', 'id'],
                'lsi_lead_history_index'
            );

            $table->index(
                ['center_id', 'email'],
                'lsi_center_email_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_student_invitations');
    }
};
