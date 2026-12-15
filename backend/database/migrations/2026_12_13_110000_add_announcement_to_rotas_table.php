<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rotas', function (Blueprint $table) {
            $table->text('announcement')->nullable();
            $table->text('published_announcement')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rotas', function (Blueprint $table) {
            $table->dropColumn(['announcement', 'published_announcement']);
        });
    }
};
