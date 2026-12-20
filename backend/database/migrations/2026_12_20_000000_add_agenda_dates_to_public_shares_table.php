<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_shares', function (Blueprint $table) {
            $table->string('kind')->default('view')->comment('view | public_rota | agenda')->change();
            $table->date('starts_on')->nullable()->after('kind');
            $table->date('ends_on')->nullable()->after('starts_on');
        });
    }

    public function down(): void
    {
        Schema::table('public_shares', function (Blueprint $table) {
            $table->dropColumn(['starts_on', 'ends_on']);
            $table->string('kind')->default('view')->comment('view | public_rota')->change();
        });
    }
};
