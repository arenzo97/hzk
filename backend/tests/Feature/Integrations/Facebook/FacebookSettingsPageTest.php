<?php

namespace Tests\Feature\Integrations\Facebook\FacebookSettingsPageTest;

use App\Filament\Pages\FacebookSettings;
use App\Filament\Pages\Integrations;
use App\Integrations\Facebook\FacebookIntegration;
use App\Integrations\IntegrationStatus;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Page;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

function actAsSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(config('filament-shield.super_admin.name')));
    test()->actingAs($user);

    return $user;
}

function storeApp(bool $connected = false, bool $enabled = false): Integration
{
    $row = Integration::for(FacebookIntegration::KEY);
    $row->enabled = $enabled;
    $row->settings = ['app_id' => '111', 'config_id' => '222'] + ($connected ? ['connected_at' => '2026-12-01T10:00:00+00:00', 'connected_by' => 1] : []);
    $row->credentials = ['app_secret' => 'the-app-secret'] + ($connected ? ['business_token' => 'the-business-token'] : []);
    $row->save();

    return $row;
}

function editApp(): TestAction
{
    return TestAction::make('edit')->schemaComponent('metaApp', 'content');
}

it('adds a facebook card that links to its settings page', function () {
    actAsSuperAdmin();
    Integration::for('microsoft')->fill([
        'enabled' => true,
        'credentials' => ['client_id' => 'c', 'client_secret' => 's'],
        'settings' => ['tenants' => ['11111111-2222-3333-4444-555555555555']],
    ])->save();

    $cards = Livewire::test(Integrations::class)->instance()->getCards();
    $card = collect($cards)->firstWhere('key', 'facebook');

    expect($cards[0]['key'])->toBe('microsoft')
        ->and($card['label'])->toBe('Facebook')
        ->and($card['status'])->toBe(IntegrationStatus::NotSetUp)
        ->and($card['capabilities'])->toBe([['label' => 'Posts', 'on' => false]])
        ->and($card['expiresSoon'])->toBeFalse()
        ->and($card['url'])->toBe(FacebookSettings::getUrl());
});

it('is only reachable by super admins', function () {
    $this->actingAs(User::factory()->create());
    $this->get('/integrations/facebook/settings')->assertForbidden();

    actAsSuperAdmin();
    $this->get('/integrations/facebook/settings')->assertOk()->assertSee('Meta app');
});

it('saves the meta app and keeps the secret when left blank', function () {
    actAsSuperAdmin();
    storeApp(connected: true);

    Livewire::test(FacebookSettings::class)
        ->callAction(editApp(), data: ['app_id' => ' 999 ', 'app_secret' => '', 'config_id' => ' 888 '])
        ->assertHasNoActionErrors();

    $row = Integration::for(FacebookIntegration::KEY)->fresh();
    expect($row->settings['app_id'])->toBe('999')
        ->and($row->settings['config_id'])->toBe('888')
        ->and($row->settings['connected_by'])->toBe(1)
        ->and($row->safeCredentials()['app_secret'])->toBe('the-app-secret')
        ->and($row->safeCredentials()['business_token'])->toBe('the-business-token');

    Livewire::test(FacebookSettings::class)
        ->callAction(editApp(), data: ['app_id' => '999', 'app_secret' => ' new-secret ', 'config_id' => '888']);

    expect(Integration::for(FacebookIntegration::KEY)->fresh()->safeCredentials()['app_secret'])->toBe('new-secret');
});

it('requires app id, secret and configuration id', function () {
    actAsSuperAdmin();

    Livewire::test(FacebookSettings::class)
        ->callAction(editApp(), data: ['app_id' => '', 'app_secret' => '', 'config_id' => ''])
        ->assertHasActionErrors(['app_id' => 'required', 'app_secret' => 'required', 'config_id' => 'required']);
});

it('shows the redirect uri to copy', function () {
    actAsSuperAdmin();

    Livewire::test(FacebookSettings::class)
        ->assertSee(route('filament.admin.integrations.facebook.callback'));
});

it('hides connect until the app is saved and shows reconnect once connected', function () {
    actAsSuperAdmin();

    Livewire::test(FacebookSettings::class)
        ->assertSchemaComponentExists('connection')
        ->assertDontSee('Connect with Facebook');

    storeApp();
    Livewire::test(FacebookSettings::class)
        ->assertActionVisible(TestAction::make('connect')->schemaComponent('connection', 'content'))
        ->assertActionHasLabel(TestAction::make('connect')->schemaComponent('connection', 'content'), 'Connect with Facebook');

    storeApp(connected: true);
    Livewire::test(FacebookSettings::class)
        ->assertActionHasLabel(TestAction::make('connect')->schemaComponent('connection', 'content'), 'Reconnect')
        ->assertActionHasUrl(TestAction::make('connect')->schemaComponent('connection', 'content'), route('filament.admin.integrations.facebook.connect'));
});

it('refreshes pages and reports the count', function () {
    actAsSuperAdmin();
    storeApp(connected: true);
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*/me/accounts*' => Http::response(['data' => [
        ['id' => 'p1', 'name' => 'One', 'link' => 'https://facebook.com/p1', 'access_token' => 't1'],
        ['id' => 'p2', 'name' => 'Two', 'link' => 'https://facebook.com/p2', 'access_token' => 't2'],
    ]])]);

    Livewire::test(FacebookSettings::class)
        ->callAction(TestAction::make('refresh')->schemaComponent('connection', 'content'))
        ->assertNotified('Found 2 Facebook Pages');

    expect(FacebookPage::count())->toBe(2);
});

it('shows a graph error when refreshing fails', function () {
    actAsSuperAdmin();
    storeApp(connected: true);
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Bad things']], 400)]);

    Livewire::test(FacebookSettings::class)
        ->callAction(TestAction::make('refresh')->schemaComponent('connection', 'content'))
        ->assertNotified();
});

it('disconnects', function () {
    actAsSuperAdmin();
    storeApp(connected: true, enabled: true);
    FacebookPage::factory()->create();

    Livewire::test(FacebookSettings::class)
        ->callAction(TestAction::make('disconnect')->schemaComponent('connection', 'content'));

    $row = Integration::for(FacebookIntegration::KEY)->fresh();
    expect($row->safeCredentials())->not->toHaveKey('business_token')
        ->and($row->enabled)->toBeFalse()
        ->and(FacebookPage::count())->toBe(1)
        ->and(FacebookPage::first()->isAvailable())->toBeFalse();
});

it('turns feeds on and off', function () {
    actAsSuperAdmin();

    Livewire::test(FacebookSettings::class)->assertActionHidden('turnOn')->assertActionHidden('turnOff');

    storeApp(connected: true);
    Livewire::test(FacebookSettings::class)->assertActionVisible('turnOn')->assertActionHidden('turnOff')
        ->callAction('turnOn');
    expect(Integration::for(FacebookIntegration::KEY)->fresh()->enabled)->toBeTrue();

    Livewire::test(FacebookSettings::class)->assertActionVisible('turnOff')->callAction('turnOff');
    expect(Integration::for(FacebookIntegration::KEY)->fresh()->enabled)->toBeFalse();
});

it('edits a page label', function () {
    actAsSuperAdmin();
    $page = FacebookPage::factory()->create(['name' => 'Original', 'label' => 'Old']);

    Livewire::test(FacebookSettings::class)
        ->callAction(TestAction::make('editLabel')->arguments(['page' => $page->id]), data: ['label' => ' New label '])
        ->assertHasNoActionErrors();
    expect($page->fresh()->label)->toBe('New label');

    Livewire::test(FacebookSettings::class)
        ->callAction(TestAction::make('editLabel')->arguments(['page' => $page->id]), data: ['label' => '']);
    expect($page->fresh()->label)->toBeNull();

    Livewire::test(FacebookSettings::class)
        ->callAction(TestAction::make('editLabel')->arguments(['page' => $page->id]), data: ['label' => str_repeat('a', 101)])
        ->assertHasActionErrors(['label' => 'max']);
});

it('lists pages with the website pages using them', function () {
    actAsSuperAdmin();
    $page = FacebookPage::factory()->create(['name' => 'North congregation']);
    FacebookPage::factory()->unavailable()->create(['name' => 'Old page']);
    Page::factory()->create(['title' => 'Visit us', 'facebook_page_id' => $page->id]);

    Livewire::test(FacebookSettings::class)
        ->assertSee('North congregation')
        ->assertSee('Visit us')
        ->assertSee('Not connected')
        ->assertSee('Available');
});

it('never renders tokens', function () {
    actAsSuperAdmin();
    storeApp(connected: true);
    FacebookPage::factory()->create(['access_token' => 'page-token-xyz']);

    $html = Livewire::test(FacebookSettings::class)->html();

    expect($html)->not->toContain('the-business-token')
        ->not->toContain('page-token-xyz')
        ->not->toContain('the-app-secret');
});

it('shows the last error for a page', function () {
    actAsSuperAdmin();
    FacebookPage::factory()->create(['last_error' => 'Graph said no']);

    Livewire::test(FacebookSettings::class)->assertSee('Graph said no');
});

it('still loads with unreadable credentials', function () {
    actAsSuperAdmin();
    storeApp(connected: true);
    Integration::query()->where('key', FacebookIntegration::KEY)->update(['credentials' => 'garbage']);

    Livewire::test(FacebookSettings::class)->assertOk()->assertSee('Meta app');
});

it('does not render a non-http link as an href', function () {
    actAsSuperAdmin();
    FacebookPage::factory()->create(['name' => 'Odd page', 'link' => 'javascript:alert(1)']);

    $html = Livewire::test(FacebookSettings::class)->assertSee('Odd page')->html();

    expect($html)->not->toContain('javascript:alert(1)');
});

it('still shows the integrations cards as not set up with unreadable credentials', function () {
    actAsSuperAdmin();
    storeApp(connected: true, enabled: true);
    Integration::query()->where('key', FacebookIntegration::KEY)->update(['credentials' => 'garbage']);

    $card = collect(Livewire::test(Integrations::class)->instance()->getCards())->firstWhere('key', 'facebook');

    expect($card['status'])->toBe(IntegrationStatus::NotSetUp);
});
