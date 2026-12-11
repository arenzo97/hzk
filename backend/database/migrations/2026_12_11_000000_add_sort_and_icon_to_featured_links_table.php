<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('featured_links', function (Blueprint $table) {
            $table->unsignedInteger('sort')
                ->default(0)
                ->after('url')
                ->comment('Display order set by dragging links in the admin. Ties fall back to creation order.');
            $table->string('icon')
                ->nullable()
                ->after('sort')
                ->comment('Optional Heroicons outline icon name, e.g. heroicon-o-calendar. Null means no icon.');
        });
    }

    public function down(): void
    {
        Schema::table('featured_links', function (Blueprint $table) {
            $table->dropColumn(['sort', 'icon']);
        });
    }
};
