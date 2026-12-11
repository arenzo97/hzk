<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facebook_pages', function (Blueprint $table) {
            $table->id();
            $table->string('graph_id')->unique()->comment('Facebook\'s Page ID');
            $table->string('name');
            $table->string('label')->nullable()->comment('Display name; falls back to the Facebook name');
            $table->string('link')->nullable();
            $table->text('access_token')->nullable()->comment('Encrypted; null means the connection can no longer reach this Page');
            $table->timestamp('last_fetched_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->foreignId('facebook_page_id')
                ->nullable()
                ->constrained('facebook_pages')
                ->nullOnDelete();
        });

        $this->restorePartialIndexes();
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('facebook_page_id');
        });

        $this->restorePartialIndexes();

        Schema::dropIfExists('facebook_pages');
    }

    /**
     * SQLite rebuilds the table to add or drop a foreign key and loses the WHERE
     * clause on these partial unique indexes, so recreate them (a no-op change on Postgres).
     */
    private function restorePartialIndexes(): void
    {
        $indexes = [
            'unique_homepage_page_only_one_true' => 'ON pages (homepage) WHERE homepage = true',
            'pages_top_level_slug_unique' => 'ON pages (slug) WHERE parent_id IS NULL',
            'pages_parent_slug_unique' => 'ON pages (parent_id, slug) WHERE parent_id IS NOT NULL',
        ];

        foreach ($indexes as $name => $definition) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
            DB::statement("CREATE UNIQUE INDEX {$name} {$definition}");
        }
    }
};
