<?php

use App\Enums\FeedbackStatus;
use App\Filament\Portal\Pages\Support;
use App\Filament\Resources\PortalFeedback\Pages\ListPortalFeedback;
use App\Filament\Resources\PortalFeedback\Pages\ViewPortalFeedback;
use App\Filament\Resources\PortalFeedback\PortalFeedbackResource;
use App\Models\PortalFaqTopic;
use App\Models\PortalFeedback;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Support\FeedbackInbox;
use App\Http\Middleware\AuthenticatePortal;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

function feedbackMember(): User
{
    $user = User::factory()->create();
    RateLimiter::clear('portal-feedback:'.$user->id);
    $user->portalSections()->attach(PortalSection::factory()->create(), ['role' => 'member']);

    return $user;
}

function feedbackStaff(string ...$permissions): User
{
    $role = Role::firstOrCreate(['name' => 'fb-'.implode('-', $permissions), 'guard_name' => 'web']);
    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }

    return User::factory()->create()->assignRole($role);
}

describe('portal form', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('portal');
    });

    it('saves a submission with the user and status new', function () {
        $user = feedbackMember();

        $feedback = app(FeedbackInbox::class)->submit($user, 'Hello', 'A message');

        expect($feedback->user_id)->toBe($user->id)
            ->and($feedback->status)->toBe(FeedbackStatus::New)
            ->and($feedback->subject)->toBe('Hello');
    });

    it('submits from the page, notifies and clears the form', function () {
        $user = feedbackMember();

        Livewire::actingAs($user)->test(Support::class)
            ->fillForm(['subject' => 'Hi', 'message' => 'Body'])
            ->call('submit')
            ->assertHasNoFormErrors()
            ->assertNotified("Thanks, we've received your feedback")
            ->assertFormSet(['subject' => null, 'message' => null]);

        expect(PortalFeedback::count())->toBe(1);
    });

    it('rejects an over-long subject and message', function () {
        $user = feedbackMember();

        Livewire::actingAs($user)->test(Support::class)
            ->fillForm(['subject' => str_repeat('a', 151), 'message' => str_repeat('b', 5001)])
            ->call('submit')
            ->assertHasFormErrors(['subject', 'message']);

        Livewire::actingAs($user)->test(Support::class)
            ->fillForm(['subject' => str_repeat('a', 150), 'message' => str_repeat('b', 5000)])
            ->call('submit')
            ->assertHasNoFormErrors();
    });

    it('refuses the 6th submission in an hour with a friendly message and allows one later', function () {
        $user = feedbackMember();
        $inbox = app(FeedbackInbox::class);
        foreach (range(1, 5) as $i) {
            $inbox->submit($user, "S$i", 'm');
        }

        expect(fn () => $inbox->submit($user, 'S6', 'm'))->toThrow(TooManyRequestsHttpException::class);

        Livewire::actingAs($user)->test(Support::class)
            ->fillForm(['subject' => 'S6', 'message' => 'm'])
            ->call('submit')
            ->assertNotified();
        expect(PortalFeedback::count())->toBe(5);

        $this->travel(61)->minutes();
        $inbox->submit($user, 'S7', 'm');
        expect(PortalFeedback::count())->toBe(6);
    });

    it('shows the Support page with an empty FAQ state and links it from home', function () {
        $user = feedbackMember();
        PortalFaqTopic::query()->delete();

        $this->actingAs($user)->get('http://portal.hzk.test/support')
            ->assertOk()->assertSee('Feedback')->assertSee('FAQ')->assertSee('No FAQ topics yet.');
        $this->actingAs($user)->get('http://portal.hzk.test/')->assertSee('/support');
    });

    it('refuses a user with no sections and no viewAll', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->get('http://portal.hzk.test/support')->assertRedirect();
        $this->assertGuest();
    });
});

describe('admin inbox', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->create()->assignRole(Role::create(['name' => config('filament-shield.super_admin.name')]));
    });

    it('lists newest first, filters by status and badges new', function () {
        $old = PortalFeedback::factory()->create(['created_at' => now()->subDay()]);
        $new = PortalFeedback::factory()->create(['created_at' => now()]);
        $done = PortalFeedback::factory()->resolved()->create(['created_at' => now()->subDays(2)]);
        $this->actingAs($this->admin);

        Livewire::test(ListPortalFeedback::class)
            ->assertCanSeeTableRecords([$new, $old, $done], inOrder: true)
            ->filterTable('status', 'new')
            ->assertCanSeeTableRecords([$new, $old])
            ->assertCanNotSeeTableRecords([$done]);

        expect(PortalFeedbackResource::getNavigationBadge())->toBe('2');
    });

    it('resolves then reopens', function () {
        $feedback = PortalFeedback::factory()->create();
        $this->actingAs($this->admin);

        Livewire::test(ViewPortalFeedback::class, ['record' => $feedback->getRouteKey()])
            ->callAction('resolve');
        $feedback->refresh();
        expect($feedback->status)->toBe(FeedbackStatus::Resolved)
            ->and($feedback->resolved_at)->not->toBeNull()
            ->and($feedback->resolved_by)->toBe($this->admin->id);

        Livewire::test(ViewPortalFeedback::class, ['record' => $feedback->getRouteKey()])
            ->callAction('reopen');
        $feedback->refresh();
        expect($feedback->status)->toBe(FeedbackStatus::New)
            ->and($feedback->resolved_at)->toBeNull()
            ->and($feedback->resolved_by)->toBeNull();
    });

    it('keeps feedback when its sender is deleted and shows Deleted user', function () {
        $feedback = PortalFeedback::factory()->create();
        $feedback->user->delete();
        $this->actingAs($this->admin);

        expect($feedback->fresh()->user_id)->toBeNull();
        $this->get(PortalFeedbackResource::getUrl())->assertOk()->assertSee('Deleted user');
        $this->get(PortalFeedbackResource::getUrl('view', ['record' => $feedback]))->assertOk()->assertSee('Deleted user');
    });

    it('forbids a role without ViewAny:PortalFeedback', function () {
        $this->actingAs(feedbackStaff('ViewAny:User'));

        $this->get(PortalFeedbackResource::getUrl())->assertForbidden();
    });

    it('allows a role with ViewAny:PortalFeedback', function () {
        $this->actingAs(feedbackStaff('ViewAny:PortalFeedback'));

        $this->get(PortalFeedbackResource::getUrl())->assertOk();
    });

    it('has no edit or create page', function () {
        expect(PortalFeedbackResource::getPages())->not->toHaveKeys(['edit', 'create']);
    });
});

describe('persistent portal auth', function () {
    it('registers AuthenticatePortal as Livewire persistent middleware', function () {
        Filament::setCurrentPanel('portal');
        Filament::getCurrentPanel()->boot();

        expect(Livewire::getPersistentMiddleware())->toContain(AuthenticatePortal::class);
    });
});

describe('admin delete', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('admin');
    });

    it('deletes from the view page with Delete permission', function () {
        $this->actingAs(feedbackStaff('ViewAny:PortalFeedback', 'View:PortalFeedback', 'Delete:PortalFeedback'));
        $one = PortalFeedback::factory()->create();

        Livewire::test(ViewPortalFeedback::class, ['record' => $one->getRouteKey()])
            ->assertActionVisible('delete')
            ->callAction('delete');

        expect(PortalFeedback::find($one->id))->toBeNull();
    });

    it('bulk deletes with DeleteAny permission', function () {
        $this->actingAs(feedbackStaff('ViewAny:PortalFeedback', 'DeleteAny:PortalFeedback'));
        $records = PortalFeedback::factory()->count(2)->create();

        Livewire::test(ListPortalFeedback::class)
            ->selectTableRecords($records->pluck('id')->all())
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

        expect(PortalFeedback::count())->toBe(0);
    });

    it('hides and refuses delete without permission', function () {
        $this->actingAs(feedbackStaff('ViewAny:PortalFeedback', 'View:PortalFeedback'));
        $one = PortalFeedback::factory()->create();

        Livewire::test(ViewPortalFeedback::class, ['record' => $one->getRouteKey()])
            ->assertActionHidden('delete');

        expect(auth()->user()->can('deleteAny', PortalFeedback::class))->toBeFalse()
            ->and(PortalFeedback::count())->toBe(1);
    });
});
