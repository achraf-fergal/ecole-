<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_student_invitations', function (Blueprint $table): void {
            $table->timestamp('email_sent_at')->nullable()->after('cancelled_at');
            $table->string('email_error', 500)->nullable()->after('email_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('lead_student_invitations', function (Blueprint $table): void {
            $table->dropColumn(['email_sent_at', 'email_error']);
        });
    }
};
