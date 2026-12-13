<?php

use App\Filament\Portal\Pages\Support;
use App\Filament\Resources\PortalFaqTopics\Pages\CreatePortalFaqTopic;
use App\Filament\Resources\PortalFaqTopics\Pages\EditPortalFaqTopic;
use App\Filament\Resources\PortalFaqTopics\Pages\ListPortalFaqTopics;
use App\Filament\Resources\PortalFaqTopics\PortalFaqTopicResource;
use App\Models\PortalFaqTopic;
use App\Models\PortalSection;
use App\Models\User;
use App\Support\SafeMarkdown;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function faqMember(): User
{
    $user = User::factory()->create();
    $user->portalSections()->attach(PortalSection::factory()->create(), ['role' => 'member']);

    return $user;
}

function faqStaff(string ...$abilities): User
{
    $role = Role::firstOrCreate(['name' => 'faq-'.implode('-', $abilities), 'guard_name' => 'web']);
    foreach ($abilities as $ability) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $ability.':PortalFaqTopic', 'guard_name' => 'web']));
    }

    return User::factory()->create()->assignRole($role);
}

describe('seed migration', function () {
    it('seeds nine published topics in order', function () {
        expect(PortalFaqTopic::count())->toBe(9)
            ->and(PortalFaqTopic::ordered()->first()->title)->toBe('What is the portal?')
            ->and(PortalFaqTopic::ordered()->pluck('sort')->all())->toBe(range(1, 9))
            ->and(PortalFaqTopic::published()->count())->toBe(9);
    });

    it('adds nothing when the table is not empty', function () {
        $migration = require database_path('migrations/2026_12_13_100004_seed_portal_faq_topics.php');
        $migration->up();

        expect(PortalFaqTopic::count())->toBe(9);
    });
});

describe('safe markdown', function () {
    it('escapes html and drops unsafe links', function () {
        $html = SafeMarkdown::toHtml("<script>alert(1)</script>\n\n[x](javascript:alert(1))");

        expect($html)->not->toContain('<script>')
            ->and($html)->not->toContain('href="javascript:');
    });
});

describe('portal tab', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('portal');
        PortalFaqTopic::query()->delete();
    });

    it('shows published topics only, in sort order', function () {
        PortalFaqTopic::create(['title' => 'Second one', 'body' => 'b', 'sort' => 2, 'is_published' => true]);
        PortalFaqTopic::create(['title' => 'First one', 'body' => 'a', 'sort' => 1, 'is_published' => true]);
        PortalFaqTopic::create(['title' => 'Hidden one', 'body' => 'c', 'sort' => 3, 'is_published' => false]);

        Livewire::actingAs(faqMember())->test(Support::class)
            ->assertSee('First one')
            ->assertSee('Second one')
            ->assertDontSee('Hidden one')
            ->assertSeeInOrder(['First one', 'Second one']);
    });

    it('keeps an empty state when there are no topics', function () {
        Livewire::actingAs(faqMember())->test(Support::class)->assertSee('No FAQ topics yet.');
    });

    it('wraps the topic body in Filament fi-prose', function () {
        PortalFaqTopic::create(['title' => 'T', 'body' => 'hello', 'sort' => 1]);

        Livewire::actingAs(faqMember())->test(Support::class)
            ->assertSeeHtml('fi-prose')
            ->assertDontSeeHtml('prose-invert');
    });

    it('renders markdown but escapes html and unsafe links', function () {
        PortalFaqTopic::create([
            'title' => 'Nasty',
            'body' => "**bold**\n\n<script>alert(1)</script>\n\n[x](javascript:alert(1))",
            'sort' => 1,
        ]);

        Livewire::actingAs(faqMember())->test(Support::class)
            ->assertSeeHtml('<strong>bold</strong>')
            ->assertDontSeeHtml('<script>alert(1)</script>')
            ->assertDontSeeHtml('href="javascript:');
    });
});

describe('admin', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('admin');
    });

    it('forbids the list without ViewAny', function () {
        $this->actingAs(User::factory()->create()->assignRole(Role::firstOrCreate(['name' => 'nobody', 'guard_name' => 'web'])));

        $this->get(PortalFaqTopicResource::getUrl())->assertForbidden();
    });

    it('lists topics with ViewAny', function () {
        $this->actingAs(faqStaff('ViewAny'));

        Livewire::test(ListPortalFaqTopics::class)
            ->assertSuccessful()
            ->assertSee('What is the portal?');
    });

    it('creates a topic with Create and validates required fields', function () {
        $this->actingAs(faqStaff('ViewAny', 'Create'));

        Livewire::test(CreatePortalFaqTopic::class)
            ->fillForm(['title' => '', 'body' => ''])
            ->call('create')
            ->assertHasFormErrors(['title' => 'required', 'body' => 'required']);

        Livewire::test(CreatePortalFaqTopic::class)
            ->fillForm(['title' => 'New topic', 'body' => 'Body', 'is_published' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(PortalFaqTopic::where('title', 'New topic')->value('sort'))->toBe(10);
    });

    it('rejects a title over 200 characters', function () {
        $this->actingAs(faqStaff('ViewAny', 'Create'));

        Livewire::test(CreatePortalFaqTopic::class)
            ->fillForm(['title' => str_repeat('a', 201), 'body' => 'b'])
            ->call('create')
            ->assertHasFormErrors(['title' => 'max']);
    });

    it('forbids create and edit without the abilities', function () {
        $this->actingAs(faqStaff('ViewAny'));

        $this->get(PortalFaqTopicResource::getUrl('create'))->assertForbidden();
        $this->get(PortalFaqTopicResource::getUrl('edit', ['record' => PortalFaqTopic::first()]))->assertForbidden();
    });

    it('edits a topic with Update', function () {
        $this->actingAs(faqStaff('ViewAny', 'Update'));
        $topic = PortalFaqTopic::first();

        Livewire::test(EditPortalFaqTopic::class, ['record' => $topic->getKey()])
            ->fillForm(['title' => 'Renamed', 'is_published' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($topic->fresh()->title)->toBe('Renamed')->and($topic->fresh()->is_published)->toBeFalse();
    });
});

describe('reorder', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('admin');
    });

    it('lets a role with Reorder:PortalFaqTopic reorder, and others not', function () {
        $this->actingAs(faqStaff('ViewAny', 'Reorder'));
        expect(auth()->user()->can('reorder', PortalFaqTopic::class))->toBeTrue();
        Livewire::test(ListPortalFaqTopics::class)->assertSuccessful();

        $this->actingAs(faqStaff('ViewAny'));
        expect(auth()->user()->can('reorder', PortalFaqTopic::class))->toBeFalse();
    });
});
