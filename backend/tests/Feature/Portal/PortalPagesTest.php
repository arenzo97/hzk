<?php

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\SectionMembersPage;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\PortalNavigation;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const PORTAL_PAGES_URL = 'http://portal.hzk.test';

function portalMember(PortalSection $section, PortalRole $role = PortalRole::Member, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->portalSections()->attach($section, ['role' => $role->value]);

    return $user;
}

function userWith(string ...$permissions): User
{
    $role = Role::firstOrCreate(['name' => 'portal-'.implode('-', $permissions), 'guard_name' => 'web']);
    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }

    return User::factory()->create()->assignRole($role);
}

beforeEach(function () {
    Filament::setCurrentPanel('portal');
});

it('shows a member only their own sections on the home page and in navigation', function () {
    $mine = PortalSection::factory()->create(['name' => 'Youth Group']);
    $theirs = PortalSection::factory()->create(['name' => 'Elders Council']);
    $user = portalMember($mine);

    $this->actingAs($user)->get(PORTAL_PAGES_URL.'/')
        ->assertOk()
        ->assertSee('Welcome, '.$user->first_name)
        ->assertSee('Youth Group')
        ->assertDontSee('Elders Council');
});

it('shows the under construction text on a section page', function () {
    $section = PortalSection::factory()->create(['name' => 'Youth Group', 'description' => 'For the young']);

    $this->actingAs(portalMember($section))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertSee('Youth Group')
        ->assertSee('For the young')
        ->assertSee('This application is under construction.')
        ->assertDontSee('/members');
});

it('links a portal admin to the members page', function () {
    $section = PortalSection::factory()->create();

    $this->actingAs(portalMember($section, PortalRole::Admin))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertSee('/sections/'.$section->slug.'/members');
});

it('answers 404 to a non-member on both section routes', function () {
    $section = PortalSection::factory()->create();
    $user = portalMember(PortalSection::factory()->create());

    $this->actingAs($user)->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)->assertNotFound();
    $this->actingAs($user)->get(PORTAL_PAGES_URL.'/sections/'.$section->slug.'/members')->assertNotFound();
});

it('answers 404 on members to an ordinary member', function () {
    $section = PortalSection::factory()->create();

    $this->actingAs(portalMember($section))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug.'/members')->assertNotFound();
});

it('shows the members page to a portal admin', function () {
    $section = PortalSection::factory()->create();
    $admin = portalMember($section, PortalRole::Admin);
    $other = portalMember($section, PortalRole::Member, ['email' => 'someone@example.com']);

    $this->actingAs($admin)->get(PORTAL_PAGES_URL.'/sections/'.$section->slug.'/members')
        ->assertOk()
        ->assertSee('someone@example.com');
});

it('badges navigation items', function () {
    $admined = PortalSection::factory()->create(['name' => 'Admined']);
    $viewed = PortalSection::factory()->create(['name' => 'Viewed']);
    $off = PortalSection::factory()->inactive()->create(['name' => 'Switched Off']);
    $user = userWith('ViewAll:PortalSection');
    $user->portalSections()->attach($admined, ['role' => PortalRole::Admin->value]);

    $this->actingAs($user);
    $html = $this->get(PORTAL_PAGES_URL.'/')->assertOk()->getContent();
    expect($html)->toContain('Admined')->toContain('Viewed')->toContain('Switched Off')
        ->toContain('Admin')->toContain('Viewing')->toContain('Inactive');
});

it('lets a view-all holder see every section but not manage members', function () {
    $a = PortalSection::factory()->create(['name' => 'Alpha Section']);
    $b = PortalSection::factory()->inactive()->create(['name' => 'Beta Section']);
    $user = userWith('ViewAll:PortalSection');

    $this->actingAs($user)->get(PORTAL_PAGES_URL.'/')->assertOk()->assertSee('Alpha Section')->assertSee('Beta Section')->assertSee('Viewing');
    $this->get(PORTAL_PAGES_URL.'/sections/'.$a->slug)->assertOk();
    $this->get(PORTAL_PAGES_URL.'/sections/'.$a->slug.'/members')->assertNotFound();
    $this->get(PORTAL_PAGES_URL.'/sections/'.$b->slug.'/members')->assertNotFound();
});

it('lets a manage-all holder manage the members of any section', function () {
    $section = PortalSection::factory()->inactive()->create();

    $this->actingAs(userWith('ManageAllMembers:PortalSection'))
        ->get(PORTAL_PAGES_URL.'/sections/'.$section->slug.'/members')->assertOk();
});

it('answers 404 to a member removed mid-session', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $user = portalMember($section);
    $user->portalSections()->attach($other, ['role' => PortalRole::Member->value]);

    $this->actingAs($user)->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)->assertOk();
    $user->portalSections()->detach($section);

    $this->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)->assertNotFound();
});

it('logs out and redirects with a friendly message when the portal refuses a user', function () {
    $section = PortalSection::factory()->create();
    $user = portalMember($section);
    $this->actingAs($user)->get(PORTAL_PAGES_URL.'/')->assertOk();
    $user->portalSections()->detach($section);

    $this->get(PORTAL_PAGES_URL.'/')->assertRedirect(Filament::getPanel('portal')->getLoginUrl());
    $this->assertGuest();

    $this->get(Filament::getPanel('portal')->getLoginUrl())
        ->assertSee("You don't have access to any portal sections yet. Ask your group's Portal Admin to invite you.");
});

it('refuses a user with no sections the same friendly way', function () {
    $this->actingAs(User::factory()->create())->get(PORTAL_PAGES_URL.'/')->assertRedirect();
    $this->assertGuest();
});

it('leaves the admin panel behaviour unchanged for refused users', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('http://admin.hzk.test/')->assertForbidden();
    $this->assertAuthenticated();
});

it('removes a member from the members page', function () {
    $section = PortalSection::factory()->create();
    $admin = portalMember($section, PortalRole::Admin);
    $mine = portalMember($section);
    $this->actingAs($admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])->callTableAction('remove', $mine);

    expect($section->members()->pluck('users.id')->all())->toBe([$admin->id]);
});

it('refuses remove and changeRole on a member of another section', function (string $action, array $data) {
    $a = PortalSection::factory()->create();
    $b = PortalSection::factory()->create();
    $admin = portalMember($a, PortalRole::Admin);
    $foreign = portalMember($b);
    $this->actingAs($admin);

    $test = Livewire::test(SectionMembersPage::class, ['slug' => $a->slug]);

    $refused = null;
    try {
        $test->callTableAction($action, $foreign, data: $data);
    } catch (Throwable $e) {
        $refused = $e;
    }
    expect($refused?->getMessage())->toContain('no longer exists');

    expect($b->members()->pluck('users.id')->all())->toBe([$foreign->id]);
    expect($foreign->portalRoleIn($b))->toBe(PortalRole::Member);
    expect($a->members()->pluck('users.id')->all())->toBe([$admin->id]);
})->with([
    'remove' => ['remove', []],
    'changeRole' => ['changeRole', ['role' => 'admin']],
]);

it('refuses a tampered section slug', function () {
    $a = PortalSection::factory()->create();
    $b = PortalSection::factory()->create();
    $admin = portalMember($a, PortalRole::Admin);
    $victim = portalMember($b);
    $this->actingAs($admin);

    $refused = null;
    try {
        Livewire::test(SectionMembersPage::class, ['slug' => $a->slug])->set('sectionSlug', $b->slug);
    } catch (Throwable $e) {
        $refused = $e;
    }
    expect($refused)->toBeInstanceOf(CannotUpdateLockedPropertyException::class);

    expect($b->members()->pluck('users.id')->all())->toBe([$victim->id]);
});

it('badges each case of a section', function () {
    $section = PortalSection::factory()->create();
    $off = PortalSection::factory()->inactive()->create();
    $viewer = userWith('ViewAll:PortalSection');

    expect(PortalNavigation::badge(portalMember($off, PortalRole::Admin), $off))->toBe('Inactive');
    expect(PortalNavigation::badge(portalMember($section, PortalRole::Admin), $section))->toBe('Admin');
    expect(PortalNavigation::badge($viewer, $section))->toBe('Viewing');
    expect(PortalNavigation::badge(portalMember($section), $section))->toBeNull();
});

it('changes a role and invites from the members page', function () {
    $section = PortalSection::factory()->create();
    $admin = portalMember($section, PortalRole::Admin);
    $member = portalMember($section);
    $this->actingAs($admin);

    $test = Livewire::test(SectionMembersPage::class, ['slug' => $section->slug]);
    $test->callTableAction('changeRole', $member, data: ['role' => 'admin'])->assertHasNoTableActionErrors();
    expect($member->portalRoleIn($section))->toBe(PortalRole::Admin);

    $test->callTableAction('invite', data: ['email' => 'new@example.com', 'first_name' => 'N', 'last_name' => 'P', 'role' => 'member'])
        ->assertHasNoTableActionErrors();
    expect(User::where('email', 'new@example.com')->exists())->toBeTrue();
});

it('shows resend only while an invite is pending', function () {
    $section = PortalSection::factory()->create();
    $admin = portalMember($section, PortalRole::Admin);
    $joined = portalMember($section, PortalRole::Member, ['last_login_at' => now()]);
    $pending = portalMember($section, PortalRole::Member, ['last_login_at' => null, 'password' => null]);
    $this->actingAs($admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])
        ->assertTableActionHidden('resendInvite', $joined)
        ->assertTableActionVisible('resendInvite', $pending);
});

it('refuses a lone admin removing themselves with a friendly error', function () {
    $section = PortalSection::factory()->create();
    $admin = portalMember($section, PortalRole::Admin);
    $this->actingAs($admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])
        ->callTableAction('remove', $admin)
        ->assertNotified();

    expect($section->members()->whereKey($admin->id)->exists())->toBeTrue();
});

it('refuses a lone admin demoting themselves', function () {
    $section = PortalSection::factory()->create();
    $admin = portalMember($section, PortalRole::Admin);
    $this->actingAs($admin);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])
        ->callTableAction('changeRole', $admin, data: ['role' => 'member']);

    expect($admin->portalRoleIn($section))->toBe(PortalRole::Admin);
});

it('lets a manage-all holder remove the last admin', function () {
    $section = PortalSection::factory()->create();
    $user = userWith('ManageAllMembers:PortalSection');
    $user->portalSections()->attach($section, ['role' => PortalRole::Admin->value]);
    $this->actingAs($user);

    Livewire::test(SectionMembersPage::class, ['slug' => $section->slug])->callTableAction('remove', $user);

    expect($section->members()->whereKey($user->id)->exists())->toBeFalse();
});

it('lists linked website pages on a section page in order', function () {
    $section = PortalSection::factory()->create();
    $b = \App\Models\Page::factory()->create(['title' => 'Rota', 'slug' => 'rota']);
    $a = \App\Models\Page::factory()->create(['title' => 'Song list', 'slug' => 'song-list']);
    $section->pages()->attach($b, ['sort' => 2]);
    $section->pages()->attach($a, ['sort' => 1]);

    $this->actingAs(portalMember($section))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertSeeInOrder(['Song list', 'Rota'])
        ->assertDontSee('This application is under construction.');
});

it('shows the placeholder when only unpublished pages are linked', function () {
    $section = PortalSection::factory()->create();
    $section->pages()->attach(\App\Models\Page::factory()->draft()->create(['title' => 'Hidden one']));

    $this->actingAs(portalMember($section))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertSee('This application is under construction.')
        ->assertDontSee('Hidden one');
});

it('still 404s a non-member on a section with linked pages', function () {
    $section = PortalSection::factory()->create();
    $section->pages()->attach(\App\Models\Page::factory()->create());

    $this->actingAs(portalMember(PortalSection::factory()->create()))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)->assertNotFound();
});

function sectionWithPages(array ...$pages): array
{
    $section = PortalSection::factory()->create();
    $models = [];
    foreach ($pages as $i => $attributes) {
        $models[] = $page = \App\Models\Page::factory()->create($attributes);
        $section->pages()->attach($page, ['sort' => $i + 1]);
    }

    return [$section, $models];
}

function viewSection(PortalSection $section)
{
    return test()->actingAs(portalMember($section))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug);
}

it('shows one card per visible page in order', function () {
    [$section] = sectionWithPages(['title' => 'Alpha Page'], ['title' => 'Beta Page']);

    viewSection($section)->assertOk()
        ->assertSeeInOrder(['Alpha Page', 'Beta Page'])
        ->assertDontSee('This application is under construction.');
});

it('renders page content as html', function () {
    [$section] = sectionWithPages(['content' => '<h2>Rota heading</h2><ul><li>Item one</li></ul>']);

    viewSection($section)->assertOk()
        ->assertSee('<h2>Rota heading</h2><ul><li>Item one</li></ul>', false)
        ->assertSee('fi-prose', false);
});

it('shows the banner image', function () {
    [$section, [$page]] = sectionWithPages(['title' => 'With banner']);
    $banner = \App\Models\Asset::create([
        'title' => 'Banner',
        'file_path' => \Illuminate\Http\UploadedFile::fake()->image('b.jpg', 20, 20)->store('assets', 'public'),
    ]);
    $page->update(['banner_asset_id' => $banner->id]);

    viewSection($section)->assertOk()->assertSee('src="'.$banner->url.'"', false);
});

it('shows attachments as download links', function () {
    [$section, [$page]] = sectionWithPages([]);
    $asset = \App\Models\Asset::create([
        'title' => 'Song sheet',
        'original_name' => 'songs.pdf',
        'file_path' => \Illuminate\Http\UploadedFile::fake()->create('songs.pdf', 10, 'application/pdf')->store('assets', 'public'),
    ]);
    $page->assets()->attach($asset);

    viewSection($section)->assertOk()
        ->assertSee('href="'.$asset->url.'"', false)
        ->assertSee('Song sheet');
});

it('shows featured links on a feature page', function () {
    [$section, [$page]] = sectionWithPages(['type' => \App\Enums\PageTypesEnum::FEATURE]);
    $page->featuredLinks()->create(['name' => 'give', 'label' => 'Give online', 'url' => 'https://give.example/now', 'icon' => 'heroicon-o-heart']);

    viewSection($section)->assertOk()
        ->assertSee('Give online')
        ->assertSee('href="https://give.example/now"', false)
        ->assertSee('<svg', false);
});

it('shows the placeholder only when no pages are visible', function () {
    [$section] = sectionWithPages(['published' => false]);

    viewSection($section)->assertOk()->assertSee('This application is under construction.');
});

it('points site-relative featured links at the website', function () {
    [$section, [$page]] = sectionWithPages(['type' => \App\Enums\PageTypesEnum::FEATURE]);
    $page->featuredLinks()->create(['name' => 'a', 'label' => 'Events', 'url' => '/events', 'icon' => 'heroicon-o-heart']);
    $page->featuredLinks()->create(['name' => 'b', 'label' => 'Elsewhere', 'url' => 'https://example.org/x', 'icon' => 'heroicon-o-heart']);

    viewSection($section)->assertOk()
        ->assertSee('href="http://hzk.test/events"', false)
        ->assertSee('href="https://example.org/x"', false);
});

it('rewrites relative hrefs in content but leaves other markup alone', function () {
    [$section] = sectionWithPages(['content' => '<p>café — ✓ <a href="/about">A</a> <a href=\'/giving\'>G</a> <a href="//cdn.example/x">C</a> <img src="/storage/pages/a.png"></p>']);

    viewSection($section)->assertOk()
        ->assertSee('href="http://hzk.test/about"', false)
        ->assertSee('href="http://hzk.test/giving"', false)
        ->assertSee('href="//cdn.example/x"', false)
        ->assertSee('src="/storage/pages/a.png"', false)
        ->assertSee('café — ✓', false);
});

function fakeFacebook(array $posts): void
{
    $row = \App\Models\Integration::for(\App\Integrations\Facebook\FacebookIntegration::KEY);
    $row->settings = ['app_id' => '111', 'config_id' => '222'];
    $row->credentials = ['app_secret' => 'secret', 'business_token' => 'business'];
    $row->enabled = true;
    $row->save();
    \Illuminate\Support\Facades\Cache::flush();
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
    \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => $posts === []
        ? \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'down']], 500)
        : \Illuminate\Support\Facades\Http::response(['data' => $posts])]);
}

function collectionWithPosts(PortalSection $section = null, int $count = 2): array
{
    $section ??= PortalSection::factory()->create();
    $collection = \App\Models\Page::factory()->collection()->create(['title' => 'Articles', 'slug' => 'articles']);
    $section->pages()->attach($collection);
    $posts = [];
    for ($i = 1; $i <= $count; $i++) {
        $posts[] = \App\Models\Page::factory()->entryOf($collection)->create([
            'title' => "Post number $i",
            'content' => "<p>Body of post $i</p>",
            'published_at' => now()->subDays($count - $i + 1),
        ]);
    }

    return [$section, $collection, $posts];
}

it('shows the embed code in the card', function () {
    $embed = \App\Models\Embed::create(['title' => 'Video', 'code' => '<iframe src="https://player.example/v1" title="vid"></iframe>']);
    [$section] = sectionWithPages(['embed_id' => $embed->id]);

    viewSection($section)->assertOk()->assertSee('<iframe src="https://player.example/v1" title="vid"></iframe>', false);
});

it('shows facebook posts in the card', function () {
    fakeFacebook([[
        'id' => 'p1', 'message' => 'Hello from the fellowship', 'created_time' => '2026-12-01T10:00:00+0000',
        'permalink_url' => 'https://facebook.com/p1',
    ]]);
    $fb = \App\Models\FacebookPage::factory()->create(['name' => 'Our Page']);
    [$section] = sectionWithPages(['facebook_page_id' => $fb->id]);

    viewSection($section)->assertOk()->assertSee('Hello from the fellowship')->assertSee('Latest from Our Page')
        ->assertSee('portal-page-card__list portal-fbposts', false);
});

it('links a facebook post to its permalink in a new tab', function () {
    fakeFacebook([[
        'id' => 'p1', 'message' => 'Hello from the fellowship', 'created_time' => '2026-12-01T10:00:00+0000',
        'permalink_url' => 'https://facebook.com/p1',
    ]]);
    $fb = \App\Models\FacebookPage::factory()->create();
    [$section] = sectionWithPages(['facebook_page_id' => $fb->id]);

    viewSection($section)->assertOk()
        ->assertSee('href="https://facebook.com/p1" target="_blank" rel="noopener noreferrer"', false);
});

it('renders no link for a facebook post whose url is not https', function () {
    fakeFacebook([[
        'id' => 'p1', 'message' => 'Hello from the fellowship', 'created_time' => '2026-12-01T10:00:00+0000',
        'permalink_url' => 'http://facebook.com/p1',
    ]]);
    $fb = \App\Models\FacebookPage::factory()->create();
    [$section] = sectionWithPages(['facebook_page_id' => $fb->id]);

    viewSection($section)->assertOk()->assertSee('Hello from the fellowship')->assertDontSee('facebook.com/p1');
});

it('renders the card without facebook posts when the service fails', function () {
    fakeFacebook([]);
    $fb = \App\Models\FacebookPage::factory()->create();
    [$section] = sectionWithPages(['title' => 'Still here', 'facebook_page_id' => $fb->id]);

    viewSection($section)->assertOk()->assertSee('Still here')->assertDontSee('Latest from');

    app()->bind(\App\Integrations\Facebook\FacebookPosts::class, fn () => throw new RuntimeException('boom'));
    viewSection($section)->assertOk()->assertSee('Still here');
});

it('lists the 12 newest live posts of a collection', function () {
    [$section, $collection] = collectionWithPosts(null, 0);
    foreach (range(1, 14) as $i) {
        \App\Models\Page::factory()->entryOf($collection)->create(['title' => "Live post $i", 'published_at' => now()->subDays(20 - $i)]);
    }
    \App\Models\Page::factory()->entryOf($collection)->draft()->create(['title' => 'Draft post']);
    \App\Models\Page::factory()->entryOf($collection)->create(['title' => 'Future post', 'published_at' => now()->addDay()]);

    $response = viewSection($section)->assertOk();
    $response->assertSee('Live post 14')->assertSee('Live post 3')
        ->assertDontSee('Live post 2<', false)
        ->assertDontSee('Draft post')->assertDontSee('Future post');
    expect(substr_count($response->getContent(), 'data-portal-post'))->toBe(12);
});

it('renders the collection posts list as a card grid', function () {
    [$section] = collectionWithPosts();

    viewSection($section)->assertOk()->assertSee('portal-posts portal-posts--grid', false);
});

it('shows no website links', function () {
    [$section] = collectionWithPosts();

    viewSection($section)->assertOk()
        ->assertDontSee('View on website')
        ->assertDontSee('See the full page')
        ->assertDontSee('href="http://hzk.test/articles', false);
});

it('opens a post in the modal', function () {
    [$section, , [$post]] = collectionWithPosts(null, 1);
    $this->actingAs(portalMember($section));

    Livewire::test(\App\Filament\Portal\Pages\SectionPage::class, ['slug' => $section->slug])
        ->mountAction('openPost', ['post' => $post->id])
        ->assertSee('Post number 1')
        ->assertSee('Body of post 1');
});

it('refuses to open a post it should not show', function (Closure $make) {
    [$section] = collectionWithPosts(null, 0);
    $post = $make($section);
    $this->actingAs(portalMember($section));

    $html = '';
    try {
        $html = Livewire::test(\App\Filament\Portal\Pages\SectionPage::class, ['slug' => $section->slug])
            ->mountAction('openPost', ['post' => $post->id])->html();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
    }
    expect($html)->not->toContain('Secret body');
})->with([
    'unlinked collection' => fn () => \App\Models\Page::factory()->entryOf(\App\Models\Page::factory()->collection()->create())->create(['content' => 'Secret body']),
    'draft post' => fn ($section) => \App\Models\Page::factory()->entryOf($section->pages()->first() ?? tap(\App\Models\Page::factory()->collection()->create(), fn ($c) => $section->pages()->attach($c)))->draft()->create(['content' => 'Secret body']),
    'other section' => fn () => \App\Models\Page::factory()->entryOf(tap(\App\Models\Page::factory()->collection()->create(), fn ($c) => PortalSection::factory()->create()->pages()->attach($c)))->create(['content' => 'Secret body']),
    'basic page' => fn ($section) => tap(\App\Models\Page::factory()->create(['content' => 'Secret body']), fn ($p) => $section->pages()->attach($p)),
]);

function embedSection(string $code): PortalSection
{
    $embed = \App\Models\Embed::create(['title' => 'E', 'code' => $code]);

    return sectionWithPages(['embed_id' => $embed->id])[0];
}

it('keeps a https iframe embed', function () {
    viewSection(embedSection('<iframe src="https://www.youtube.com/embed/abc" title="Vid" width="560" height="315" allowfullscreen></iframe>'))
        ->assertOk()->assertSee('<iframe src="https://www.youtube.com/embed/abc"', false)->assertSee('title="Vid"', false);
});

it('drops scripts, bad iframes and handlers from an embed', function () {
    $code = '<script>alert(1)</script><iframe src="https://ok.example/p" onload="alert(2)"></iframe>'
        .'<iframe src="javascript:alert(3)"></iframe><iframe src="http://plain.example/x"></iframe><iframe src="data:text/html,hi"></iframe><div>stray</div>';

    $html = viewSection(embedSection($code))->assertOk()->getContent();

    expect($html)->toContain('src="https://ok.example/p"')
        ->not->toContain('alert(1)')->not->toContain('onload')->not->toContain('javascript:alert(3)')
        ->not->toContain('plain.example')->not->toContain('data:text/html')->not->toContain('stray');
});

it('renders nothing for an embed with no safe iframe', function () {
    viewSection(embedSection('<script>alert(1)</script>'))->assertOk()->assertDontSee('portal-page-card__embed', false)->assertDontSee('alert(1)');
});

it('sanitises page content but keeps normal formatting', function () {
    [$section] = sectionWithPages(['content' => '<h2>Head</h2><ul><li>One</li></ul><a href="https://x.example/a">L</a><img src="https://x.example/i.png"><script>alert(1)</script><img src="x" onerror="alert(2)">']);

    $html = viewSection($section)->assertOk()->getContent();

    expect($html)->toContain('<h2>Head</h2>')->toContain('<ul><li>One</li></ul>')->toContain('href="https://x.example/a"')
        ->toContain('src="https://x.example/i.png"')->not->toContain('alert(1)')->not->toContain('onerror');
});

it('sanitises post content in the modal', function () {
    [$section, , [$post]] = collectionWithPosts(null, 1);
    $post->update(['content' => '<h2>Post head</h2><script src="https://evil.example/x.js"></script><img src="x" onerror="alert(2)">']);
    $this->actingAs(portalMember($section));

    Livewire::test(\App\Filament\Portal\Pages\SectionPage::class, ['slug' => $section->slug])
        ->mountAction('openPost', ['post' => $post->id])
        ->assertSee('Post head')
        ->assertDontSee('evil.example')
        ->assertDontSee('onerror');
});

it('falls back to the sanitised content when the href rewrite fails', function () {
    $page = \App\Models\Page::factory()->create(['content' => '<p>Kept text <a href="/a">A</a></p>'.str_repeat('x', 5000)]);
    $old = ini_set('pcre.backtrack_limit', '10');
    $html = app(\App\Portal\Sections\SectionPages::class)->contentHtml($page);
    ini_set('pcre.backtrack_limit', $old);

    expect($html)->toContain('Kept text');
});

it('adapts the grid modifier to the number of visible pages', function (int $count, ?string $modifier) {
    $pages = array_map(fn ($i) => ['title' => 'Grid Page '.$i], range(1, $count));
    [$section] = sectionWithPages(...$pages);

    $response = viewSection($section)->assertOk();
    if ($modifier) {
        $response->assertSee('portal-page-grid '.$modifier, false);
    } else {
        $response->assertSee('class="portal-page-grid"', false)
            ->assertDontSee('portal-page-grid--count', false);
    }
})->with([
    'one page' => [1, 'portal-page-grid--count-1'],
    'two pages' => [2, 'portal-page-grid--count-2'],
    'three pages' => [3, null],
]);

it('shows the members header action to a portal admin only', function () {
    $section = PortalSection::factory()->create();
    $url = '/sections/'.$section->slug.'/members';

    $this->actingAs(portalMember($section, PortalRole::Admin))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertSee('fi-header-actions-ctn', false)
        ->assertSee($url)
        ->assertSee('Members');

    $this->actingAs(portalMember($section))->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertDontSee($url);
});

it('renders the members link once, inside the header actions', function () {
    $section = PortalSection::factory()->create();
    $url = '/sections/'.$section->slug.'/members';

    $html = $this->actingAs(portalMember($section, PortalRole::Admin))
        ->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)->getContent();

    expect(substr_count($html, $url))->toBe(1);
    [$before, $after] = explode('fi-header-actions-ctn', $html, 2);
    expect($before)->not->toContain($url);
    expect(substr($after, 0, 2000))->toContain($url);
});

it('shows the members header action to a manage-all holder who is not a member', function () {
    $section = PortalSection::factory()->create();

    $this->actingAs(userWith('ManageAllMembers:PortalSection'))
        ->get(PORTAL_PAGES_URL.'/sections/'.$section->slug)
        ->assertOk()
        ->assertSee('/sections/'.$section->slug.'/members');
});

it('does not show the members action to the admin of an inactive section', function () {
    $section = PortalSection::factory()->inactive()->create();
    $admin = portalMember($section, PortalRole::Admin);

    $response = $this->actingAs($admin)->get(PORTAL_PAGES_URL.'/sections/'.$section->slug);

    $response->assertRedirect();
    expect($response->getContent())->not->toContain('/sections/'.$section->slug.'/members');
});
