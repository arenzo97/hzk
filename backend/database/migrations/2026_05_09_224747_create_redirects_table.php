<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('redirects', function (Blueprint $table) {
            $table->id();
            $table->string('source_path')
                ->unique()
                ->comment('Path on this site that triggers the redirect, e.g. /connect');
            $table->string('destination_url', 2048)
                ->comment('Full URL visitors are sent to');
            $table->integer('status_code')
                ->default(302)
                ->comment('301 = permanent, 302 = temporary');
            $table->string('label')
                ->nullable()
                ->comment('Internal note for admins');
            $table->boolean('is_active')
                ->default(true);
            $table->unsignedBigInteger('hits')
                ->default(0);
            $table->timestamp('last_hit_at')
                ->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
        });
    }


    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('redirects');
    }

};
