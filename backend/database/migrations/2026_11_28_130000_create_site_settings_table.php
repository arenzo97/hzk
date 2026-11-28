<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Organisation-wide details shown on the website. Holds a single row.
     */
    public function up(): void
    {
        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('subtitle')
                ->nullable()
                ->comment('Tagline shown under the homepage title');
            $table->json('highlights')
                ->nullable()
                ->comment('Key facts about the organisation: [{title, description}]');
            $table->foreignId('banner_asset_id')
                ->nullable()
                ->constrained('assets')
                ->nullOnDelete()
                ->comment('Homepage banner image');
            $table->foreignId('favicon_asset_id')
                ->nullable()
                ->constrained('assets')
                ->nullOnDelete()
                ->comment('Browser tab icon');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_settings');
    }
};
