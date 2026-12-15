<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_series_section', function (Blueprint $table) {
            $table->foreignId('calendar_series_id')->constrained('calendar_series')->cascadeOnDelete();
            $table->foreignId('portal_section_id')->constrained('portal_sections')->cascadeOnDelete();

            $table->unique(['calendar_series_id', 'portal_section_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_series_section');
    }
};
