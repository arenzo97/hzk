<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portal_section_id')->constrained('portal_sections')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status')->default('draft')->comment('draft | published');
            $table->boolean('availability_open')->default(false);
            $table->string('availability_mode')->default('available_unavailable')->comment('available_unavailable | unavailable_only');
            $table->timestamp('availability_requested_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('changes_published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rotas');
    }
};
