<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('placement_test_results', function (Blueprint $table): void {
            $table->decimal('overall_percentage', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('placement_test_results', function (Blueprint $table): void {
            $table->dropColumn('overall_percentage');
        });
    }
};
