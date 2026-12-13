<?php

namespace Tests\Feature\Portal\Admin\SectionPagesRelationManagerTest;

use App\Filament\Resources\PortalSections\Pages\EditPortalSection;
use App\Filament\Resources\PortalSections\RelationManagers\PagesRelationManager;
use App\Models\Page;
use App\Models\PortalSection;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->create()->assignRole(Role::create(['name' => config('filament-shield.super_admin.name')]));
    $this->section = PortalSection::factory()->create();
});

function manager(PortalSection $section)
{
    return Livewire::test(PagesRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditPortalSection::class]);
}

it('attaches a published page', function () {
    $page = Page::factory()->create();
    $this->actingAs($this->admin);

    manager($this->section)
        ->callTableAction('attach', data: ['recordId' => $page->id])
        ->assertHasNoTableActionErrors();

    expect($this->section->pages()->pluck('pages.id')->all())->toBe([$page->id]);
});

it('does not offer unpublished, scheduled, entry or already attached pages', function () {
    $draft = Page::factory()->draft()->create(['title' => 'Draftpage']);
    $scheduled = Page::factory()->create(['title' => 'Schedpage', 'published_at' => now()->addDay()]);
    $collection = Page::factory()->collection()->create(['title' => 'Collpage']);
    $entry = Page::factory()->entryOf($collection)->create(['title' => 'Entrypage']);
    $attached = Page::factory()->create(['title' => 'Attachedpage']);
    $this->section->pages()->attach($attached);
    $ok = Page::factory()->create(['title' => 'Okpage']);
    $this->actingAs($this->admin);

    $component = manager($this->section)->mountTableAction('attach')->instance();
    $method = new \ReflectionMethod($component, 'getMountedActionSchema');
    $options = $method->invoke($component)->getFlatFields()['recordId']->getOptions();

    expect($options)->toHaveKey($ok->id)
        ->toHaveKey($collection->id)
        ->not->toHaveKey($draft->id)
        ->not->toHaveKey($scheduled->id)
        ->not->toHaveKey($entry->id)
        ->not->toHaveKey($attached->id);
});

it('detaches a page', function () {
    $page = Page::factory()->create();
    $this->section->pages()->attach($page);
    $this->actingAs($this->admin);

    manager($this->section)->callTableAction('detach', $page);

    expect($this->section->pages()->count())->toBe(0);
});

it('reorders pages by updating sort', function () {
    $a = Page::factory()->create();
    $b = Page::factory()->create();
    $this->section->pages()->attach($a, ['sort' => 1]);
    $this->section->pages()->attach($b, ['sort' => 2]);
    $this->actingAs($this->admin);

    manager($this->section)->call('reorderTable', [$b->id, $a->id]);

    expect($this->section->pages()->pluck('pages.id')->all())->toBe([$b->id, $a->id]);
});

it('hides the relation manager from a role that cannot update sections', function () {
    $role = Role::firstOrCreate(['name' => 'viewer', 'guard_name' => 'web']);
    foreach (['View:PortalSection', 'ViewAny:PortalSection'] as $name) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    }
    $this->actingAs(User::factory()->create()->assignRole($role));

    expect(PagesRelationManager::canViewForRecord($this->section, EditPortalSection::class))->toBeFalse();
});

it('shows the relation manager to an admin', function () {
    $this->actingAs($this->admin);

    expect(PagesRelationManager::canViewForRecord($this->section, EditPortalSection::class))->toBeTrue();
});

it('qualifies the order by columns so PostgreSQL is not ambiguous', function () {
    $this->actingAs($this->admin);

    $table = manager($this->section)->instance()->getTable();
    $query = $table->getQuery();
    $columns = collect($query->getQuery()->orders)->pluck('column')->map(fn ($c) => (string) $c);

    expect($table->getReorderColumn())->toBe('portal_section_page.sort')
        ->and($columns->all())->not->toContain('sort')
        ->and($columns->all())->toContain('portal_section_page.sort')
        ->and($columns->all())->toContain('portal_section_page.id');
});

it('does not reorder for a role that cannot update sections', function () {
    $a = Page::factory()->create();
    $b = Page::factory()->create();
    $this->section->pages()->attach($a, ['sort' => 1]);
    $this->section->pages()->attach($b, ['sort' => 2]);
    $role = Role::firstOrCreate(['name' => 'viewer', 'guard_name' => 'web']);
    foreach (['View:PortalSection', 'ViewAny:PortalSection'] as $name) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    }
    $this->actingAs(User::factory()->create()->assignRole($role));

    manager($this->section)->call('reorderTable', [$b->id, $a->id]);

    expect($this->section->pages()->pluck('pages.id')->all())->toBe([$a->id, $b->id]);
});

it('appends attached pages at the end', function () {
    $a = Page::factory()->create();
    $b = Page::factory()->create();
    $c = Page::factory()->create();
    $this->section->pages()->attach($c, ['sort' => 7]);
    $this->actingAs($this->admin);

    manager($this->section)->callTableAction('attach', data: ['recordId' => $a->id]);
    manager($this->section)->callTableAction('attach', data: ['recordId' => $b->id]);

    expect($this->section->pages()->pluck('pages.id')->all())->toBe([$c->id, $a->id, $b->id])
        ->and($this->section->pages()->get()->pluck('pivot.sort')->all())->toBe([7, 8, 9]);
});

it('breaks sort ties by pivot id', function () {
    $a = Page::factory()->create();
    $b = Page::factory()->create();
    $this->section->pages()->attach($b, ['sort' => 0]);
    $this->section->pages()->attach($a, ['sort' => 0]);

    expect($this->section->pages()->pluck('pages.id')->all())->toBe([$b->id, $a->id]);
});
