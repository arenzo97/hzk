<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Site identity (name, logo, footer text, accent colours, banner placement), so nothing is hard-coded in the frontend.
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
            $table->string('accent_color', 7)
                ->nullable()
                ->comment('Accent colour (hex, e.g. #4b1d3f) for light mode: footer and hero glow');
            $table->string('accent_color_dark', 7)
                ->nullable()
                ->comment('Accent colour (hex) used when the visitor\'s device is in dark mode');
            $table->boolean('banner_on_all_pages')
                ->default(false)
                ->comment('Show the banner image behind every page title, not just the homepage');
        });
    }

    public function down(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('logo_asset_id');
            $table->dropColumn(['site_name', 'footer_text', 'accent_color', 'accent_color_dark', 'banner_on_all_pages']);
        });
    }
};
