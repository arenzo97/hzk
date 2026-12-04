<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('socialite_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('provider_id');
            $table->string('tenant_id')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'tenant_id', 'provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('socialite_users');
    }
};
