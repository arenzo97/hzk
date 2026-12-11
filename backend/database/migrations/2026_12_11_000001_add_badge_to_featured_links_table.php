<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('featured_links', function (Blueprint $table) {
            $table->string('badge', 3)
                ->nullable()
                ->after('icon')
                ->comment('Optional 1-3 characters shown instead of an icon, e.g. "EV". Null shows the label\'s first letter.');
        });
    }

    public function down(): void
    {
        Schema::table('featured_links', function (Blueprint $table) {
            $table->dropColumn('badge');
        });
    }
};
