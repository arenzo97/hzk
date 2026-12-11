<?php

namespace Tests\Feature\PageFacebookFormTest;

use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Integrations\Facebook\FacebookIntegration;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Page;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function turnOn(): void
{
    $row = Integration::for(FacebookIntegration::KEY);
    $row->settings = ['app_id' => '111', 'config_id' => '222'];
    $row->credentials = ['app_secret' => 'secret', 'business_token' => 'business'];
    $row->enabled = true;
    $row->save();
}

function editPage(Page $page)
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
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

it('lets an editor pick a facebook page', function () {
    turnOn();
    $fb = FacebookPage::factory()->create();
    $page = Page::factory()->create();

    editPage($page)
        ->assertFormFieldVisible('facebook_page_id')
        ->fillForm(['facebook_page_id' => $fb->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->facebook_page_id)->toBe($fb->id);

    editPage($page)
        ->assertFormSet(['facebook_page_id' => $fb->id])
        ->fillForm(['facebook_page_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->facebook_page_id)->toBeNull();
});

it('hides the section while feeds are off', function () {
    FacebookPage::factory()->create();

    editPage(Page::factory()->create())->assertFormFieldHidden('facebook_page_id');
});

it('still shows a linked page so it can be cleared when feeds are off', function () {
    $fb = FacebookPage::factory()->create();
    $page = Page::factory()->create(['facebook_page_id' => $fb->id]);

    editPage($page)
        ->assertFormFieldVisible('facebook_page_id')
        ->fillForm(['facebook_page_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->facebook_page_id)->toBeNull();
});

it('lists only available pages, plus the current one marked not connected', function () {
    turnOn();
    $b = FacebookPage::factory()->create(['name' => 'Bravo']);
    $a = FacebookPage::factory()->create(['name' => 'Zulu', 'label' => 'Alpha']);
    $gone = FacebookPage::factory()->unavailable()->create(['name' => 'Gone']);
    $other = FacebookPage::factory()->unavailable()->create(['name' => 'Other']);
    $broken = FacebookPage::factory()->create(['name' => 'Broken']);
    FacebookPage::whereKey($broken->id)->update(['access_token' => 'not-encrypted']);

    $options = fn ($component) => $component->instance()->form->getComponent('facebook_page_id')->getOptions();

    $plain = editPage(Page::factory()->create());
    expect($options($plain))->toBe([$a->id => 'Alpha', $b->id => 'Bravo']);

    $linked = editPage(Page::factory()->create(['facebook_page_id' => $gone->id]));
    expect($options($linked))->toBe([$a->id => 'Alpha', $b->id => 'Bravo', $gone->id => 'Gone (not connected)']);
    expect($other->id)->not->toBeIn(array_keys($options($linked)));
});

it('rejects an id that is not an option', function () {
    turnOn();
    $gone = FacebookPage::factory()->unavailable()->create();
    $page = Page::factory()->create();

    editPage($page)
        ->fillForm(['facebook_page_id' => $gone->id])
        ->call('save')
        ->assertHasFormErrors(['facebook_page_id']);

    editPage($page)
        ->fillForm(['facebook_page_id' => 999999])
        ->call('save')
        ->assertHasFormErrors(['facebook_page_id']);

    expect($page->refresh()->facebook_page_id)->toBeNull();
});

it('saves a custom heading for the facebook posts section', function () {
    turnOn();
    $fb = FacebookPage::factory()->create();
    $page = Page::factory()->create(['facebook_page_id' => $fb->id]);

    editPage($page)
        ->assertFormFieldVisible('facebook_heading')
        ->fillForm(['facebook_heading' => '  News from our congregation  '])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->facebook_heading)->toBe('News from our congregation');

    editPage($page)
        ->fillForm(['facebook_heading' => ''])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->facebook_heading)->toBeNull();

    editPage($page)
        ->fillForm(['facebook_heading' => str_repeat('a', 121)])
        ->call('save')
        ->assertHasFormErrors(['facebook_heading' => 'max']);
});
