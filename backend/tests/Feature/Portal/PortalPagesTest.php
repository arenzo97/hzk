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
        ->assertSee('href="http://hzk.test/song-list"', false)
        ->assertSee('target="_blank"', false)
        ->assertSee('rel="noopener noreferrer"', false)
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

it('points a collection page to the full page on the website', function () {
    [$section] = sectionWithPages(['type' => \App\Enums\PageTypesEnum::COLLECTION, 'slug' => 'articles', 'title' => 'Articles']);

    viewSection($section)->assertOk()
        ->assertSee('See the full page on the website')
        ->assertSee('href="http://hzk.test/articles"', false);
});

it('does not show the full page line on a basic page', function () {
    [$section] = sectionWithPages([]);

    viewSection($section)->assertOk()->assertDontSee('See the full page on the website');
});

it('gives every card a safe view on website link', function () {
    [$section] = sectionWithPages(['slug' => 'about']);

    viewSection($section)->assertOk()
        ->assertSee('View on website')
        ->assertSee('href="http://hzk.test/about" target="_blank" rel="noopener noreferrer"', false);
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
        ->assertSee("href='http://hzk.test/giving'", false)
        ->assertSee('href="//cdn.example/x"', false)
        ->assertSee('src="/storage/pages/a.png"', false)
        ->assertSee('café — ✓', false);
});
