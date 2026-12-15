<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_shares', function (Blueprint $table) {
            $table->id();
            $table->morphs('shareable');
            $table->string('kind')->default('view')->comment('view | public_rota');
            $table->string('token', 64)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['shareable_type', 'shareable_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_shares');
    }
};
