<?php

namespace Tests\Feature\FeaturedLinkApiTest;

use App\Models\Page;

function featuredJson(Page $page): array
{
    return test()->getJson("/api/pages/{$page->id}/featured")->assertOk()->json();
}

it('returns featured links ordered by sort then id', function () {
    $page = Page::factory()->create();
    $page->featuredLinks()->create(['name' => 'b', 'label' => 'B', 'url' => '/b', 'sort' => 2]);
    $page->featuredLinks()->create(['name' => 'a', 'label' => 'A', 'url' => '/a', 'sort' => 1]);
    $page->featuredLinks()->create(['name' => 'c', 'label' => 'C', 'url' => '/c', 'sort' => 2]);

    expect(array_column(featuredJson($page), 'label'))->toBe(['A', 'B', 'C']);
});

it('keeps creation order for links that all have the default sort', function () {
    $page = Page::factory()->create();
    foreach (['First', 'Second', 'Third'] as $label) {
        $page->featuredLinks()->create(['name' => $label, 'label' => $label, 'url' => '/x']);
    }

    expect(array_column(featuredJson($page), 'label'))->toBe(['First', 'Second', 'Third']);
});

it('returns the icon name and its svg markup', function () {
    $page = Page::factory()->create();
    $page->featuredLinks()->create(['name' => 'e', 'label' => 'Events', 'url' => '/events', 'icon' => 'heroicon-o-calendar']);

    $link = featuredJson($page)[0];

    expect($link['icon'])->toBe('heroicon-o-calendar')
        ->and($link['icon_svg'])->toStartWith('<svg');
});

it('returns a null icon_svg when no icon is set', function () {
    $page = Page::factory()->create();
    $page->featuredLinks()->create(['name' => 'e', 'label' => 'Events', 'url' => '/events']);

    expect(featuredJson($page)[0]['icon_svg'])->toBeNull();
});

it('returns a null icon_svg for an unknown icon name instead of failing', function () {
    $page = Page::factory()->create();
    $page->featuredLinks()->create(['name' => 'x', 'label' => 'X', 'url' => '/x', 'icon' => 'heroicon-o-not-a-real-icon']);
    $page->featuredLinks()->create(['name' => 's', 'label' => 'S', 'url' => '/s', 'icon' => 'heroicon-s-calendar']);

    expect(array_column(featuredJson($page), 'icon_svg'))->toBe([null, null]);
});

it('returns the custom letters for a link', function () {
    $page = Page::factory()->create();
    $page->featuredLinks()->create(['name' => 'e', 'label' => 'Events', 'url' => '/events', 'badge' => 'EV']);

    expect(featuredJson($page)[0]['badge'])->toBe('EV');
});
