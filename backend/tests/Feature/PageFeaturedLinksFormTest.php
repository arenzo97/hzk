<?php

namespace Tests\Feature\PageFeaturedLinksFormTest;

use App\Enums\PageTypesEnum;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Page;
use App\Models\User;
use App\Support\Heroicons;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function editPage(Page $page)
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
}

function link(string $label, string $url = '/events', ?string $icon = null): array
{
    return ['name' => $label, 'label' => $label, 'url' => $url, 'icon' => $icon];
}

function homepage(): Page
{
    return Page::factory()->create(['homepage' => true]);
}

function featurePage(): Page
{
    return Page::factory()->create(['type' => PageTypesEnum::FEATURE]);
}

beforeEach(function () {
    $user = User::factory()->create();
    $role = Role::create(['name' => 'editor']);
    foreach (['ViewAny:Page', 'View:Page', 'Update:Page'] as $permission) {
        $role->givePermissionTo(Permission::create(['name' => $permission]));
    }
    $user->assignRole($role);

    Filament::setCurrentPanel('admin');
    $this->actingAs($user);
});

it('shows the featured links editor for the homepage and labels it Quick links', function () {
    editPage(homepage())
        ->assertFormFieldVisible('featured_links')
        ->assertSee('Quick links');
});

it('shows the featured links editor for feature pages', function () {
    editPage(featurePage())
        ->assertFormFieldVisible('featured_links')
        ->assertDontSee('Quick links');
});

it('hides the featured links editor for basic pages', function () {
    editPage(Page::factory()->create())->assertFormFieldHidden('featured_links');
});

it('saves the dragged order of featured links', function () {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [link('B'), link('A')]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->featuredLinks->pluck('label')->all())->toBe(['B', 'A']);
});

it('saves an icon and leaves it empty by default', function () {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [link('Events', icon: 'heroicon-o-calendar'), link('Give')]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->featuredLinks->pluck('icon')->all())->toBe(['heroicon-o-calendar', null]);
});

it('rejects an icon that is not a heroicons outline icon', function (string $icon) {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [link('Events', icon: $icon)]])
        ->call('save')
        ->assertHasFormErrors();

    expect($page->fresh()->featuredLinks)->toBeEmpty();
})->with(['heroicon-s-calendar', 'heroicon-o-not-a-real-icon', '../../etc/passwd']);

it('accepts internal paths and full urls', function (string $url) {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [link('Go', $url)]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->featuredLinks->first()->url)->toBe($url);
})->with(['/events', '/', 'https://example.com/give', 'http://example.com', 'mailto:office@example.com', 'tel:+441234567890']);

it('rejects urls that are not site paths or web addresses', function (string $url) {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [link('Go', $url)]])
        ->call('save')
        ->assertHasFormErrors();

    expect($page->fresh()->featuredLinks)->toBeEmpty();
})->with(['javascript:alert(1)', 'events', '//evil.example.com', 'ftp://example.com/file']);

it('caps the homepage at 8 quick links but not feature pages', function () {
    $nine = array_map(fn (int $i) => link("Link {$i}"), range(1, 9));

    editPage(homepage())
        ->fillForm(['featured_links' => $nine])
        ->call('save')
        ->assertHasFormErrors(['featured_links']);

    $feature = featurePage();
    editPage($feature)
        ->fillForm(['featured_links' => $nine])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($feature->fresh()->featuredLinks)->toHaveCount(9);
});

it('finds icons by readable name', function () {
    expect(Heroicons::search('calen'))->toHaveKey('heroicon-o-calendar')
        ->and(Heroicons::search('calen'))->not->toHaveKey('heroicon-s-calendar')
        ->and(Heroicons::label('heroicon-o-academic-cap'))->toBe('Academic cap');
});

it('lets admins type label, url and icon directly in each link row', function () {
    $page = homepage();
    $page->featuredLinks()->create(['name' => 'Old', 'label' => 'Old', 'url' => '/old']);

    $html = editPage($page)->html();

    preg_match_all('/<input[^>]*wire:model[^=]*="data\.featured_links\.[^."]+\.(label|url)"[^>]*>/', $html, $inputs);
    expect($inputs[0])->toHaveCount(2);
    foreach ($inputs[0] as $input) {
        expect($input)->not->toContain('readonly');
    }
    expect($html)->not->toContain('Edit details');
});

it('fills the admin identifier from the label', function () {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [['label' => 'Watch live', 'url' => '/live', 'icon' => null]]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->featuredLinks->first()->name)->toBe('Watch live');
});

it('requires a label and url for each link', function (array $item) {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [$item]])
        ->call('save')
        ->assertHasFormErrors();

    expect($page->fresh()->featuredLinks)->toBeEmpty();
})->with([
    'no label' => [['label' => '', 'url' => '/x']],
    'no url' => [['label' => 'X', 'url' => '']],
]);

it('sizes icon previews itself instead of relying on css classes the admin may not have', function () {
    $label = Heroicons::optionLabel('heroicon-o-heart');

    expect($label)->toContain('width="20"')
        ->and($label)->toContain('height="20"')
        ->and($label)->toContain('Heart');
});

it('saves up to 3 custom letters and leaves them empty by default', function () {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [
            ['label' => 'Events', 'url' => '/events', 'badge' => 'EV'],
            ['label' => 'Give', 'url' => '/give'],
        ]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->featuredLinks->pluck('badge')->all())->toBe(['EV', null]);
});

it('rejects more than 3 custom letters', function () {
    $page = homepage();

    editPage($page)
        ->fillForm(['featured_links' => [['label' => 'Events', 'url' => '/events', 'badge' => 'EVNT']]])
        ->call('save')
        ->assertHasFormErrors();

    expect($page->fresh()->featuredLinks)->toBeEmpty();
});
