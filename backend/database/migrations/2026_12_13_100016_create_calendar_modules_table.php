<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portal_section_id')->constrained('portal_sections')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('name', 60);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['portal_section_id', 'sort']);
        });

        // One Rota module per section. SQLite partial indexes work too, but the service also checks it.
        DB::statement("CREATE UNIQUE INDEX calendar_modules_one_rota_per_section ON calendar_modules (portal_section_id) WHERE kind = 'rota'");
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_modules');
    }
};
