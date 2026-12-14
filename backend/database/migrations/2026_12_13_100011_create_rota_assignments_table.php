<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rota_date_id')->constrained('rota_dates')->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->foreignId('rota_role_id')->nullable()->constrained('rota_roles')->cascadeOnDelete();
            $table->string('note', 80)->nullable();
            $table->timestamps();

            $table->unique(['rota_date_id', 'person_id', 'rota_role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rota_assignments');
    }
};
