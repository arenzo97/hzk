<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Collection pages (blogs, articles, sermons...) hold their entries as child pages.
 * An entry is a page whose parent_id points at a top-level collection page.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Leftovers from an abandoned polymorphic design; only exist in old local databases.
        Schema::dropIfExists('collectables');
        Schema::dropIfExists('collections');

        Schema::table('pages', function (Blueprint $table) {
            $table->foreignId('parent_id')
                ->nullable()
                ->after('id')
                ->constrained('pages')
                ->restrictOnDelete()
                ->comment('Collection page this entry belongs to; null for top-level pages');
            $table->text('excerpt')
                ->nullable()
                ->after('content')
                ->comment('Short summary shown on collection listings');
            $table->string('image')
                ->nullable()
                ->after('excerpt')
                ->comment('Featured image path on the public disk');
            $table->timestamp('published_at')
                ->nullable()
                ->after('published')
                ->comment('Publish date; a future date schedules the page');

            $table->dropUnique(['slug']);
        });

        // SQLite rebuilds the table to add the foreign key and loses the partial WHERE on this index.
        DB::statement('DROP INDEX IF EXISTS unique_homepage_page_only_one_true');
        DB::statement('CREATE UNIQUE INDEX unique_homepage_page_only_one_true ON pages (homepage) WHERE homepage = true');

        // Slugs are unique among siblings: /articles/news and /sermons/news can coexist.
        DB::statement('CREATE UNIQUE INDEX pages_top_level_slug_unique ON pages (slug) WHERE parent_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX pages_parent_slug_unique ON pages (parent_id, slug) WHERE parent_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS pages_top_level_slug_unique');
        DB::statement('DROP INDEX IF EXISTS pages_parent_slug_unique');

        Schema::table('pages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['excerpt', 'image', 'published_at']);
            $table->unique('slug');
        });
    }
};
