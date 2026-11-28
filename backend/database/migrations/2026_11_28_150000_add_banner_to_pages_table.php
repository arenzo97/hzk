<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->foreignId('banner_asset_id')
                ->nullable()
                ->constrained('assets')
                ->nullOnDelete()
                ->comment('Banner image for this page; overrides the site banner from Site settings');
        });

        $this->restorePartialIndexes();
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('banner_asset_id');
        });

        $this->restorePartialIndexes();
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
