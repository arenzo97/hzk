<?php

namespace Tests\Feature\Portal\SectionPagesTest;

use App\Models\Page;
use App\Models\PortalSection;
use App\Portal\Sections\SectionPages;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('returns published page models in sort order', function () {
    $section = PortalSection::factory()->create();
    $second = Page::factory()->create(['title' => 'Rota', 'slug' => 'rota']);
    $first = Page::factory()->create(['title' => 'Song list', 'slug' => 'song-list']);
    $section->pages()->attach($second, ['sort' => 2]);
    $section->pages()->attach($first, ['sort' => 1]);

    $pages = app(SectionPages::class)->visibleFor($section);

    expect($pages->every(fn ($page) => $page instanceof Page))->toBeTrue()
        ->and($pages->pluck('title')->all())->toBe(['Song list', 'Rota'])
        ->and(app(SectionPages::class)->urlFor($pages->first()))->toBe('http://hzk.test/song-list');
});

it('eager loads banner, assets and featured links', function () {
    $section = PortalSection::factory()->create();
    $section->pages()->attach(Page::factory()->create());

    $page = app(SectionPages::class)->visibleFor($section)->first();

    expect($page->relationLoaded('banner'))->toBeTrue()
        ->and($page->relationLoaded('assets'))->toBeTrue()
        ->and($page->relationLoaded('featuredLinks'))->toBeTrue();
});

it('runs the same number of queries for one page or three', function () {
    $count = function (int $pages) {
        $section = PortalSection::factory()->create();
        foreach (Page::factory()->count($pages)->create() as $page) {
            $section->pages()->attach($page);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(SectionPages::class)->visibleFor($section);

        return count(DB::getQueryLog());
    };

    expect($count(3))->toBe($count(1));
});

it('hides unpublished pages but keeps them attached', function () {
    $section = PortalSection::factory()->create();
    $section->pages()->attach(Page::factory()->draft()->create());
    $section->pages()->attach(Page::factory()->create(['title' => 'Live', 'slug' => 'live']));

    expect(app(SectionPages::class)->visibleFor($section)->pluck('title')->all())->toBe(['Live'])
        ->and($section->pages()->count())->toBe(2);
});

it('removes the pivot row when a page is deleted', function () {
    $section = PortalSection::factory()->create();
    $page = Page::factory()->create();
    $section->pages()->attach($page);

    $page->forceDelete();

    expect($section->pages()->count())->toBe(0);
});

it('links the homepage to the site root', function () {
    $page = Page::factory()->create(['homepage' => true, 'slug' => 'home']);

    expect(app(SectionPages::class)->urlFor($page))->toBe('http://hzk.test/');
});

it('avoids a double slash when the site url has a trailing slash', function () {
    config(['portal.site_url' => 'http://hzk.test/']);
    $page = Page::factory()->create(['slug' => 'about']);

    expect(app(SectionPages::class)->urlFor($page))->toBe('http://hzk.test/about');
});

it('refuses to attach the same page twice', function () {
    $section = PortalSection::factory()->create();
    $page = Page::factory()->create();
    $section->pages()->attach($page);

    $section->pages()->attach($page);
})->throws(UniqueConstraintViolationException::class);

it('hides a page scheduled for the future', function () {
    $section = PortalSection::factory()->create();
    $section->pages()->attach(Page::factory()->create(['published_at' => now()->addDay()]));

    expect(app(SectionPages::class)->visibleFor($section))->toBeEmpty()
        ->and($section->pages()->count())->toBe(1);
});

it('hides entry pages', function () {
    $section = PortalSection::factory()->create();
    $collection = Page::factory()->collection()->create();
    $section->pages()->attach(Page::factory()->entryOf($collection)->create());

    expect(app(SectionPages::class)->visibleFor($section))->toBeEmpty();
});

it('hides a soft-deleted page but keeps its pivot row', function () {
    $section = PortalSection::factory()->create();
    $page = Page::factory()->create();
    $section->pages()->attach($page);

    $page->delete();

    expect(app(SectionPages::class)->visibleFor($section))->toBeEmpty()
        ->and(DB::table('portal_section_page')->count())->toBe(1);
});

it('offers only live top-level pages as linkable', function () {
    $live = Page::factory()->create();
    Page::factory()->draft()->create();
    Page::factory()->create(['published_at' => now()->addDay()]);
    $collection = Page::factory()->collection()->create();
    Page::factory()->entryOf($collection)->create();

    expect(app(SectionPages::class)->linkableQuery()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$live->id, $collection->id])->sort()->values()->all());
});

it('eager loads embed and facebook page', function () {
    $section = PortalSection::factory()->create();
    $section->pages()->attach(Page::factory()->create());

    $page = app(SectionPages::class)->visibleFor($section)->first();

    expect($page->relationLoaded('embed'))->toBeTrue()->and($page->relationLoaded('facebookPage'))->toBeTrue();
});

it('returns latest live posts newest first, limited', function () {
    $collection = Page::factory()->collection()->create();
    $old = Page::factory()->entryOf($collection)->create(['published_at' => now()->subDays(3)]);
    $new = Page::factory()->entryOf($collection)->create(['published_at' => now()->subDay()]);
    Page::factory()->entryOf($collection)->draft()->create();
    Page::factory()->entryOf($collection)->create(['published_at' => now()->addDay()]);

    $posts = app(SectionPages::class)->latestPosts($collection);

    expect($posts->pluck('id')->all())->toBe([$new->id, $old->id])
        ->and($posts->first()->relationLoaded('banner'))->toBeTrue()
        ->and($posts->first()->relationLoaded('author'))->toBeTrue()
        ->and(app(SectionPages::class)->latestPosts($collection, 1))->toHaveCount(1);
});

it('finds only posts of a visible linked collection of the section', function () {
    $section = PortalSection::factory()->create();
    $collection = Page::factory()->collection()->create();
    $section->pages()->attach($collection);
    $post = Page::factory()->entryOf($collection)->create();

    expect(app(SectionPages::class)->findPost($section, $post->id)->id)->toBe($post->id);

    $collection->update(['published' => false]);
    expect(fn () => app(SectionPages::class)->findPost($section, $post->id))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
});

it('returns no facebook posts without a page and never throws', function () {
    $service = app(SectionPages::class);
    expect($service->facebookPostsFor(Page::factory()->create()))->toBe([]);

    app()->bind(\App\Integrations\Facebook\FacebookPosts::class, fn () => throw new RuntimeException('boom'));
    $page = Page::factory()->create(['facebook_page_id' => \App\Models\FacebookPage::factory()->create()->id]);
    expect($service->facebookPostsFor($page->load('facebookPage')))->toBe([]);
});
