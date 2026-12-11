<?php

namespace Tests\Feature\Integrations\Facebook\FacebookModelTest;

use App\Integrations\Facebook\FacebookIntegration;
use App\Integrations\IntegrationStatus;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Page;
use Illuminate\Support\Facades\DB;

it('encrypts page tokens and hides them from arrays', function () {
    $page = FacebookPage::factory()->create(['access_token' => 'page-token-123']);

    expect(DB::table('facebook_pages')->value('access_token'))->not->toBe('page-token-123')
        ->and($page->fresh()->safeToken())->toBe('page-token-123')
        ->and($page->toArray())->not->toHaveKey('access_token');
});

it('treats an undecryptable token as unavailable', function () {
    $page = FacebookPage::factory()->create();
    DB::table('facebook_pages')->where('id', $page->id)->update(['access_token' => 'garbage']);

    $page = $page->fresh();

    expect($page->safeToken())->toBeNull()
        ->and($page->isAvailable())->toBeFalse();
});

it('treats a missing token as unavailable', function () {
    $page = FacebookPage::factory()->unavailable()->create();

    expect($page->safeToken())->toBeNull()
        ->and($page->isAvailable())->toBeFalse()
        ->and(FacebookPage::available()->count())->toBe(0);
});

it('falls back to the facebook name for the label', function () {
    $page = FacebookPage::factory()->make(['name' => 'Our Church', 'label' => null]);
    expect($page->displayLabel())->toBe('Our Church');

    $page->label = 'Main';
    expect($page->displayLabel())->toBe('Main');
});

it('truncates recorded errors to 500 characters', function () {
    $page = FacebookPage::factory()->create();

    $page->recordError(str_repeat('x', 800));

    expect(strlen($page->fresh()->last_error))->toBe(500);
});

it('records success by clearing the error', function () {
    $page = FacebookPage::factory()->create(['last_error' => 'boom']);

    $page->recordSuccess();

    expect($page->fresh()->last_error)->toBeNull()
        ->and($page->fresh()->last_fetched_at)->not->toBeNull();
});

it('nulls a website page link when its facebook page is deleted', function () {
    $facebook = FacebookPage::factory()->create();
    $page = Page::factory()->create(['facebook_page_id' => $facebook->id]);

    expect($page->facebookPage->is($facebook))->toBeTrue()
        ->and($facebook->pages)->toHaveCount(1);

    $facebook->delete();

    expect($page->fresh()->facebook_page_id)->toBeNull();
});

it('reports not set up, off and on', function () {
    $facebook = app(FacebookIntegration::class);

    expect($facebook->status($facebook->stored()))->toBe(IntegrationStatus::NotSetUp);

    $row = Integration::for(FacebookIntegration::KEY);
    $row->credentials = ['app_secret' => 's'];
    $row->settings = ['app_id' => '1', 'config_id' => '2'];
    $row->save();
    expect($facebook->status($facebook->stored()))->toBe(IntegrationStatus::NotSetUp);

    $row->credentials = ['app_secret' => 's', 'business_token' => 't'];
    $row->save();
    expect($facebook->status($facebook->stored()))->toBe(IntegrationStatus::Off)
        ->and($facebook->isOn())->toBeFalse();

    $row->enabled = true;
    $row->save();
    expect($facebook->status($facebook->stored()))->toBe(IntegrationStatus::On)
        ->and($facebook->isOn())->toBeTrue();
});

it('treats unreadable credentials as not connected', function () {
    Integration::create(['key' => 'facebook', 'enabled' => true, 'settings' => ['app_id' => '1', 'config_id' => '2']]);
    DB::table('integrations')->where('key', 'facebook')->update(['credentials' => 'garbage']);

    $facebook = app(FacebookIntegration::class);

    expect($facebook->status($facebook->stored()))->toBe(IntegrationStatus::NotSetUp)
        ->and($facebook->isOn())->toBeFalse();
});
