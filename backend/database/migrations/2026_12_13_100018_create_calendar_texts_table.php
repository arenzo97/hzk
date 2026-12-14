<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_module_id')->constrained('calendar_modules')->cascadeOnDelete();
            $table->foreignId('calendar_entry_id')->constrained('calendar_entries')->cascadeOnDelete();
            $table->text('body');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['calendar_module_id', 'calendar_entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_texts');
    }
};
