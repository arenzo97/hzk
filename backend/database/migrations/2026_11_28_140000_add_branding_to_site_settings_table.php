<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Site identity shown in the header and footer, so nothing is hard-coded in the frontend.
     */
    public function up(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->string('site_name')
                ->nullable()
                ->comment('Organisation name: homepage link text, page titles, footer');
            $table->foreignId('logo_asset_id')
                ->nullable()
                ->constrained('assets')
                ->nullOnDelete()
                ->comment('Logo shown next to the site name in the header and footer');
            $table->string('footer_text')
                ->nullable()
                ->comment('Copyright line in the site footer, shown after "© <current year>"');
        });
    }

    public function down(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('logo_asset_id');
            $table->dropColumn(['site_name', 'footer_text']);
        });
    }
};
