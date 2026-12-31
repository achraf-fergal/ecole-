<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_financial_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedBigInteger('authorized_by_user_id');
            $table->string('pricing_mode', 20);
            $table->string('authorization_note', 500);
            $table->timestamp('authorized_at');

            $table->index(['center_id', 'enrollment_id'], 'enroll_fin_auth_center_enrollment_index');
            $table->index(['center_id', 'authorized_by_user_id', 'authorized_at'], 'enroll_fin_auth_center_actor_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_financial_authorizations');
    }
};
