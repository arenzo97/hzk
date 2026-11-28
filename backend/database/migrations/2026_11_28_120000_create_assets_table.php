<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('disk')->default('public');
            $table->string('file_path')->comment('Path on the disk, e.g. assets/abc123.pdf');
            $table->string('original_name')->nullable()->comment('File name as uploaded');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable()->comment('Bytes');
            $table->string('alt_text')->nullable()->comment('Image description for screen readers');
            $table->text('description')->nullable();
            $table->foreignId('uploaded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('asset_page', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('page_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['asset_id', 'page_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_page');
        Schema::dropIfExists('assets');
    }
};
