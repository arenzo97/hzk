<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_entry_section', function (Blueprint $table) {
            $table->foreignId('calendar_entry_id')->constrained('calendar_entries')->cascadeOnDelete();
            $table->foreignId('portal_section_id')->constrained('portal_sections')->cascadeOnDelete();

            $table->unique(['calendar_entry_id', 'portal_section_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_entry_section');
    }
};
