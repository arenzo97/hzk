<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_section_page', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portal_section_id')->constrained('portal_sections')->cascadeOnDelete();
            $table->foreignId('page_id')->constrained('pages')->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['portal_section_id', 'page_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_section_page');
    }
};
