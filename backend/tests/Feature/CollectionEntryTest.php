<?php

namespace Tests\Feature;

use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Filament\Resources\PageResource\RelationManagers\EntriesRelationManager;
use App\Filament\Resources\Redirects\Pages\CreateRedirect;
use App\Models\Page;
use App\Models\Redirect;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CollectionEntryTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Page $articles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        foreach (['Page', 'Redirect'] as $subject) {
            foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $action) {
                $role->givePermissionTo(Permission::create(['name' => "{$action}:{$subject}"]));
            }
        }
        $this->admin->assignRole($role);
        $this->actingAs($this->admin);

        Filament::setCurrentPanel('admin');

        $this->articles = Page::factory()->collection()->create(['title' => 'Articles', 'slug' => 'articles']);
    }

    // --- Model rules ---------------------------------------------------------

    public function test_entry_parent_must_be_a_top_level_collection(): void
    {
        $basic = Page::factory()->create();
        $entry = Page::factory()->entryOf($this->articles)->create();

        foreach ([$basic, $entry] as $invalidParent) {
            try {
                Page::factory()->entryOf($invalidParent)->create();
                $this->fail('Expected the hierarchy guard to reject this parent.');
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_collection_with_entries_cannot_be_deleted_or_change_type(): void
    {
        Page::factory()->entryOf($this->articles)->create();

        try {
            $this->articles->delete();
            $this->fail('Expected delete to be blocked.');
        } catch (LogicException) {
            $this->assertNotSoftDeleted($this->articles);
        }

        $this->expectException(LogicException::class);
        $this->articles->update(['type' => 'basic']);
    }

    public function test_publishing_stamps_published_at_once(): void
    {
        $entry = Page::factory()->entryOf($this->articles)->draft()->create();
        $this->assertNull($entry->published_at);

        $entry->update(['published' => true]);
        $stamped = $entry->fresh()->published_at;
        $this->assertNotNull($stamped);

        $this->travel(1)->day();
        $entry->update(['title' => 'Edited']);
        $this->assertTrue($stamped->equalTo($entry->fresh()->published_at));
    }

    public function test_slugs_are_unique_among_siblings_only(): void
    {
        $sermons = Page::factory()->collection()->create(['slug' => 'sermons']);

        Page::factory()->entryOf($this->articles)->create(['slug' => 'news']);
        Page::factory()->entryOf($sermons)->create(['slug' => 'news']);
        Page::factory()->create(['slug' => 'news']);

        $this->expectException(QueryException::class);
        Page::factory()->entryOf($this->articles)->create(['slug' => 'news']);
    }

    // --- API -----------------------------------------------------------------

    public function test_pages_api_only_returns_top_level_pages(): void
    {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'first-post']);

        $this->getJson('/api/pages')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.slug', 'articles');

        $this->getJson('/api/pages/first-post')->assertNotFound();
    }

    public function test_entries_api_lists_live_entries_newest_first(): void
    {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'older', 'published_at' => now()->subDays(2)]);
        Page::factory()->entryOf($this->articles)->create(['slug' => 'newer', 'published_at' => now()->subDay()]);
        Page::factory()->entryOf($this->articles)->draft()->create(['slug' => 'draft']);
        Page::factory()->entryOf($this->articles)->create(['slug' => 'scheduled', 'published_at' => now()->addDay()]);

        $this->getJson('/api/pages/articles/entries')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', 'newer')
            ->assertJsonPath('data.0.path', '/articles/newer')
            ->assertJsonPath('data.1.slug', 'older')
            ->assertJsonMissingPath('data.0.content')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_entries_api_falls_back_to_content_for_missing_summary(): void
    {
        Page::factory()->entryOf($this->articles)->create([
            'excerpt' => null,
            'content' => '<h2>Heading</h2><p>First paragraph.</p>',
        ]);

        $this->getJson('/api/pages/articles/entries')
            ->assertOk()
            ->assertJsonPath('data.0.excerpt', 'Heading First paragraph.');
    }

    public function test_entry_api_returns_content_and_hides_drafts(): void
    {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'hello', 'content' => '<p>Hi</p>']);
        Page::factory()->entryOf($this->articles)->draft()->create(['slug' => 'secret']);

        $this->getJson('/api/pages/articles/entries/hello')
            ->assertOk()
            ->assertJsonPath('data.content', '<p>Hi</p>')
            ->assertJsonPath('data.author', Page::firstWhere('slug', 'hello')->author->name);

        $this->getJson('/api/pages/articles/entries/secret')->assertNotFound();
        $this->getJson('/api/pages/articles/entries/missing')->assertNotFound();
    }

    public function test_entries_api_404s_for_unpublished_or_non_collection_pages(): void
    {
        Page::factory()->collection()->draft()->create(['slug' => 'hidden']);
        Page::factory()->create(['slug' => 'about']);

        $this->getJson('/api/pages/hidden/entries')->assertNotFound();
        $this->getJson('/api/pages/about/entries')->assertNotFound();
    }

    // --- Admin ---------------------------------------------------------------

    public function test_admin_can_create_an_entry_under_a_collection(): void
    {
        Livewire::test(CreateEntry::class, ['parentRecord' => $this->articles])
            ->fillForm([
                'title' => 'First post',
                'slug' => 'first-post',
                'excerpt' => 'Summary',
                'content' => '<p>The body of the post</p>',
                'published' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = Page::firstWhere('slug', 'first-post');
        $this->assertTrue($entry->parent->is($this->articles));
        $this->assertSame($this->admin->id, $entry->user_id);
        $this->assertSame('/articles/first-post', $entry->path());
        $this->assertStringContainsString('The body of the post', $entry->content);
    }

    public function test_entry_form_rejects_sibling_slug_and_redirect_clash(): void
    {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'taken']);
        Redirect::create(['source_path' => '/articles/redirected', 'destination_url' => 'https://example.com']);

        foreach (['taken', 'redirected'] as $slug) {
            Livewire::test(CreateEntry::class, ['parentRecord' => $this->articles])
                ->fillForm(['title' => 'Post', 'slug' => $slug])
                ->call('create')
                ->assertHasFormErrors(['slug']);
        }

        // A top-level page may reuse an entry's slug.
        Page::factory()->create(['slug' => 'taken']);
        $this->assertSame(2, Page::where('slug', 'taken')->count());
    }

    public function test_admin_screens_render_and_page_list_hides_entries(): void
    {
        $entry = Page::factory()->entryOf($this->articles)->create(['title' => 'Nested post title']);

        $this->get(PageResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Articles')
            ->assertDontSee('Nested post title');

        $this->assertTrue(EntriesRelationManager::canViewForRecord($this->articles, EditPage::class));
        $this->assertFalse(EntriesRelationManager::canViewForRecord(Page::factory()->create(), EditPage::class));

        $this->freshRequest();
        $this->get(EntryResource::getUrl('edit', ['parent' => $this->articles, 'record' => $entry]))
            ->assertOk()
            ->assertSee('Nested post title');

        $this->freshRequest();
        $this->get(EntryResource::getUrl('create', ['parent' => $this->articles]))->assertOk();
    }

    public function test_collection_edit_page_lists_its_posts(): void
    {
        Page::factory()->entryOf($this->articles)->create(['title' => 'Nested post title']);

        $this->get(PageResource::getUrl('edit', ['record' => $this->articles]))
            ->assertOk()
            ->assertSee('Nested post title')
            ->assertSee(EntryResource::getUrl('create', ['parent' => $this->articles]), escape: false);
    }

    public function test_redirect_form_rejects_entry_paths(): void
    {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'hello']);

        Livewire::test(CreateRedirect::class)
            ->fillForm([
                'source_path' => '/articles/hello',
                'destination_url' => 'https://example.com',
                'status_code' => 302,
            ])
            ->call('create')
            ->assertHasFormErrors(['source_path']);
    }

    /**
     * Filament resolves nested URL parameters from a request-scoped "originalRequest";
     * php-fpm starts fresh per request, but a test's app instance survives between calls.
     */
    protected function freshRequest(): void
    {
        $this->app->forgetScopedInstances();
    }
}
