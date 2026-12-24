<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('placement_item_bank_entries', function (Blueprint $table): void {
            // Supports the default center-scoped active/retired list order.
            $table->index(
                ['center_id', 'status', 'updated_at', 'id'],
                'placement_item_bank_entries_listing_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('placement_item_bank_entries', function (Blueprint $table): void {
            $table->dropIndex('placement_item_bank_entries_listing_idx');
        });
    }
};
