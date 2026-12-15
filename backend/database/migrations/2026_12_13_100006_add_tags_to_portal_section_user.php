<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_section_person', function (Blueprint $table) {
            $table->json('tags')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('portal_section_person', function (Blueprint $table) {
            $table->dropColumn('tags');
        });
    }
};
