<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_availabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rota_date_id')->constrained('rota_dates')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status')->comment('available | unavailable');
            $table->timestamps();

            $table->unique(['rota_date_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rota_availabilities');
    }
};
