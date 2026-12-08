<?php

namespace Tests\Feature\CollectionEntryTest;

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
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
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
});

/**
 * Filament resolves nested URL parameters from a request-scoped "originalRequest";
 * php-fpm starts fresh per request, but a test's app instance survives between calls.
 */
function freshRequest(): void
{
    app()->forgetScopedInstances();
}

describe('model rules', function () {
    it('only accepts a top-level collection as an entry parent', function () {
        $basic = Page::factory()->create();
        $entry = Page::factory()->entryOf($this->articles)->create();

        foreach ([$basic, $entry] as $invalidParent) {
            expect(fn () => Page::factory()->entryOf($invalidParent)->create())->toThrow(LogicException::class);
        }
    });

    it('stops a collection with entries from being deleted or changing type', function () {
        Page::factory()->entryOf($this->articles)->create();

        expect(fn () => $this->articles->delete())->toThrow(LogicException::class);
        $this->assertNotSoftDeleted($this->articles);

        expect(fn () => $this->articles->update(['type' => 'basic']))->toThrow(LogicException::class);
    });

    it('stamps published_at only the first time an entry is published', function () {
        $entry = Page::factory()->entryOf($this->articles)->draft()->create();
        expect($entry->published_at)->toBeNull();

        $entry->update(['published' => true]);
        $stamped = $entry->fresh()->published_at;
        expect($stamped)->not->toBeNull();

        $this->travel(1)->day();
        $entry->update(['title' => 'Edited']);
        expect($stamped->equalTo($entry->fresh()->published_at))->toBeTrue();
    });

    it('keeps slugs unique among siblings only', function () {
        $sermons = Page::factory()->collection()->create(['slug' => 'sermons']);

        Page::factory()->entryOf($this->articles)->create(['slug' => 'news']);
        Page::factory()->entryOf($sermons)->create(['slug' => 'news']);
        Page::factory()->create(['slug' => 'news']);

        expect(fn () => Page::factory()->entryOf($this->articles)->create(['slug' => 'news']))
            ->toThrow(QueryException::class);
    });
});

describe('api', function () {
    it('only returns top-level pages from the pages api', function () {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'first-post']);

        $this->getJson('/api/pages')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.slug', 'articles');

        $this->getJson('/api/pages/first-post')->assertNotFound();
    });

    it('lists live entries newest first', function () {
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
    });

    it('falls back to the content when an entry has no summary', function () {
        Page::factory()->entryOf($this->articles)->create([
            'excerpt' => null,
            'content' => '<h2>Heading</h2><p>First paragraph.</p>',
        ]);

        $this->getJson('/api/pages/articles/entries')
            ->assertOk()
            ->assertJsonPath('data.0.excerpt', 'Heading First paragraph.');
    });

    it('returns entry content and hides drafts', function () {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'hello', 'content' => '<p>Hi</p>']);
        Page::factory()->entryOf($this->articles)->draft()->create(['slug' => 'secret']);

        $this->getJson('/api/pages/articles/entries/hello')
            ->assertOk()
            ->assertJsonPath('data.content', '<p>Hi</p>')
            ->assertJsonPath('data.author', Page::firstWhere('slug', 'hello')->author->name);

        $this->getJson('/api/pages/articles/entries/secret')->assertNotFound();
        $this->getJson('/api/pages/articles/entries/missing')->assertNotFound();
    });

    it('404s entries for unpublished or non-collection pages', function () {
        Page::factory()->collection()->draft()->create(['slug' => 'hidden']);
        Page::factory()->create(['slug' => 'about']);

        $this->getJson('/api/pages/hidden/entries')->assertNotFound();
        $this->getJson('/api/pages/about/entries')->assertNotFound();
    });
});

describe('admin', function () {
    it('lets an admin create an entry under a collection', function () {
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
        expect($entry->parent->is($this->articles))->toBeTrue()
            ->and($entry->user_id)->toBe($this->admin->id)
            ->and($entry->path())->toBe('/articles/first-post')
            ->and($entry->content)->toContain('The body of the post');
    });

    it('rejects an entry slug that clashes with a sibling or a redirect', function () {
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
        expect(Page::where('slug', 'taken')->count())->toBe(2);
    });

    it('renders the admin screens and hides entries from the page list', function () {
        $entry = Page::factory()->entryOf($this->articles)->create(['title' => 'Nested post title']);

        $this->get(PageResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Articles')
            ->assertDontSee('Nested post title');

        expect(EntriesRelationManager::canViewForRecord($this->articles, EditPage::class))->toBeTrue()
            ->and(EntriesRelationManager::canViewForRecord(Page::factory()->create(), EditPage::class))->toBeFalse();

        freshRequest();
        $this->get(EntryResource::getUrl('edit', ['parent' => $this->articles, 'record' => $entry]))
            ->assertOk()
            ->assertSee('Nested post title');

        freshRequest();
        $this->get(EntryResource::getUrl('create', ['parent' => $this->articles]))->assertOk();
    });

    it('lists a collection\'s posts on its edit page', function () {
        Page::factory()->entryOf($this->articles)->create(['title' => 'Nested post title']);

        $this->get(PageResource::getUrl('edit', ['record' => $this->articles]))
            ->assertOk()
            ->assertSee('Nested post title')
            ->assertSee(EntryResource::getUrl('create', ['parent' => $this->articles]), escape: false);
    });

    it('rejects entry paths in the redirect form', function () {
        Page::factory()->entryOf($this->articles)->create(['slug' => 'hello']);

        Livewire::test(CreateRedirect::class)
            ->fillForm([
                'source_path' => '/articles/hello',
                'destination_url' => 'https://example.com',
                'status_code' => 302,
            ])
            ->call('create')
            ->assertHasFormErrors(['source_path']);
    });
});
