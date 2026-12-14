<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_section_person', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portal_section_id')->constrained('portal_sections')->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->string('role')->default('member')->comment('member | admin');
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['portal_section_id', 'person_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_section_person');
    }
};
