<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reusable embed snippets (videos, maps, forms...). A page shows at most one
 * embed; the same embed can be shown on many pages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('embeds', function (Blueprint $table) {
            $table->id();
            $table->string('title')->comment('Admin name, also the iframe title for screen readers where applicable');
            $table->text('code')->comment('Embed code pasted from the provider; rendered unescaped on the page');
            $table->timestamps();
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->foreignId('embed_id')
                ->nullable()
                ->constrained('embeds')
                ->nullOnDelete()
                ->comment('Embed shown on this page, below the content');
        });

        $this->restorePartialIndexes();
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('embed_id');
        });

        $this->restorePartialIndexes();

        Schema::dropIfExists('embeds');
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
