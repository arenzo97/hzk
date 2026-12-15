<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_series_id')->nullable()->constrained('calendar_series')->nullOnDelete();
            $table->boolean('is_detached')->default(false);
            $table->string('type')->default('event');
            $table->date('date')->index();
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->string('title');
            $table->string('venue')->nullable();
            $table->foreignId('owner_section_id')->nullable()->constrained('portal_sections')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_entries');
    }
};
