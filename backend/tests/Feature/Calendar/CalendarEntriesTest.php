<?php

namespace Tests\Feature\Calendar\CalendarEntriesTest;

use App\Enums\CalendarEntryType;
use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarSeries;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaDate;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function holder(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));

    return $user;
}

function adminOf(PortalSection $section): User
{
    $user = User::factory()->create();
    Members::add($section, $user, PortalRole::Admin);

    return $user;
}

function data(array $extra = []): array
{
    return array_merge(['type' => 'event', 'date' => '2026-03-01', 'starts_at' => '10:30', 'ends_at' => '12:00', 'title' => 'Rehearsal', 'venue' => 'Studio', 'section_ids' => []], $extra);
}

it('links a Portal Admin\'s team entry to their own section only', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $admin = adminOf($section);

    $entry = app(CalendarEntries::class)->create($admin, data(['section_ids' => [$other->id]]), $section);

    expect($entry->owner_section_id)->toBe($section->id)
        ->and($entry->isCentral())->toBeFalse()
        ->and($entry->created_by)->toBe($admin->id)
        ->and($entry->sections()->pluck('portal_sections.id')->all())->toBe([$section->id]);

    $updated = app(CalendarEntries::class)->update($admin, $entry, ['title' => 'Renamed', 'section_ids' => [$other->id]]);

    expect($updated->title)->toBe('Renamed')
        ->and($updated->sections->pluck('id')->all())->toBe([$section->id]);
});

it('lets a Manage:CalendarEntry holder link any teams to a team entry', function () {
    $section = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();

    $entry = app(CalendarEntries::class)->create(holder(), data(['section_ids' => [$other->id]]), $section);

    expect($entry->sections()->pluck('portal_sections.id')->sort()->values()->all())->toBe([$section->id, $other->id]);
});

/** A rota date and a text note of $section on $entry. */
function teamData(PortalSection $section, CalendarEntry $entry): array
{
    $rota = Rota::factory()->create(['portal_section_id' => $section->id]);
    $date = RotaDate::create(['rota_id' => $rota->id, 'calendar_entry_id' => $entry->id]);
    $module = CalendarModule::create(['portal_section_id' => $section->id, 'kind' => 'text', 'name' => 'Notes', 'sort' => 5]);
    $text = CalendarText::create(['calendar_module_id' => $module->id, 'calendar_entry_id' => $entry->id, 'body' => '<p>x</p>']);

    return [$date, $text];
}

it('removing a team in an edit deletes that team\'s rota dates and notes on the entry', function () {
    $music = PortalSection::factory()->create();
    $media = PortalSection::factory()->create();
    $entry = app(CalendarEntries::class)->create(holder(), data(['section_ids' => [$music->id, $media->id]]), null);
    [$musicDate, $musicText] = teamData($music, $entry);
    [$mediaDate, $mediaText] = teamData($media, $entry);

    app(CalendarEntries::class)->update(holder(), $entry, ['section_ids' => [$music->id]]);

    expect(RotaDate::query()->whereKey($mediaDate->id)->exists())->toBeFalse()
        ->and(CalendarText::query()->whereKey($mediaText->id)->exists())->toBeFalse()
        ->and(RotaDate::query()->whereKey($musicDate->id)->exists())->toBeTrue()
        ->and(CalendarText::query()->whereKey($musicText->id)->exists())->toBeTrue();
});

it('turning an event into a holiday deletes every team\'s rota dates and notes on it', function () {
    $music = PortalSection::factory()->create();
    $entry = app(CalendarEntries::class)->create(holder(), data(['section_ids' => [$music->id]]), null);
    [$date, $text] = teamData($music, $entry);

    app(CalendarEntries::class)->update(holder(), $entry, ['type' => 'holiday']);

    expect(RotaDate::query()->whereKey($date->id)->exists())->toBeFalse()
        ->and(CalendarText::query()->whereKey($text->id)->exists())->toBeFalse()
        ->and($entry->sections()->count())->toBe(0);
});

it('refuses a Portal Admin creating for another section or a central entry', function () {
    $section = PortalSection::factory()->create();
    $admin = adminOf($section);
    $service = app(CalendarEntries::class);

    expect(fn () => $service->create($admin, data(), PortalSection::factory()->create()))->toThrow(AuthorizationException::class);
    expect(fn () => $service->create($admin, data(), null))->toThrow(AuthorizationException::class);
});

it('does not let a Portal Admin edit a central entry', function () {
    $section = PortalSection::factory()->create();
    $admin = adminOf($section);
    $entry = CalendarEntry::factory()->create(['owner_section_id' => null]);
    $entry->sections()->attach($section);
    $service = app(CalendarEntries::class);

    expect($service->canManageEntry($admin, $entry))->toBeFalse();
    expect(fn () => $service->update($admin, $entry, ['title' => 'x']))->toThrow(AuthorizationException::class);
    expect(fn () => $service->delete($admin, $entry))->toThrow(AuthorizationException::class);
});

it('does not let a plain member or an admin of another section manage a team entry', function () {
    $section = PortalSection::factory()->create();
    $entry = CalendarEntry::factory()->create(['owner_section_id' => $section->id]);
    $member = User::factory()->create();
    Members::add($section, $member);

    expect(app(CalendarEntries::class)->canManageEntry($member, $entry))->toBeFalse();
    expect(app(CalendarEntries::class)->canManageEntry(adminOf(PortalSection::factory()->create()), $entry))->toBeFalse();
});

it('lets Manage:CalendarEntry holders create central entries and holidays', function () {
    $user = holder();
    $section = PortalSection::factory()->create();
    $service = app(CalendarEntries::class);

    $event = $service->create($user, data(['section_ids' => [$section->id]]), null);
    $holiday = $service->create($user, data(['type' => 'holiday', 'title' => 'Bank holiday', 'starts_at' => null, 'ends_at' => null]), null);

    expect($event->isCentral())->toBeTrue()
        ->and($event->sections)->toHaveCount(1)
        ->and($holiday->type)->toBe(CalendarEntryType::Holiday);
});

it('gives holidays no sections', function () {
    $section = PortalSection::factory()->create();

    $holiday = app(CalendarEntries::class)->create(holder(), data(['type' => 'holiday', 'section_ids' => [$section->id]]), null);

    expect($holiday->sections()->count())->toBe(0);
});

it('does not let a Portal Admin create a holiday', function () {
    $section = PortalSection::factory()->create();

    expect(fn () => app(CalendarEntries::class)->create(adminOf($section), data(['type' => 'holiday']), $section))
        ->toThrow(AuthorizationException::class);
});

it('detaches a series entry when it is edited on its own', function () {
    $series = CalendarSeries::factory()->create();
    $entry = CalendarEntry::factory()->create(['calendar_series_id' => $series->id]);

    $updated = app(CalendarEntries::class)->update(holder(), $entry, ['title' => 'Special']);

    expect($updated)->title->toBe('Special')->is_detached->toBeTrue();
});

it('keeps a standalone entry undetached when edited', function () {
    $entry = CalendarEntry::factory()->create();

    expect(app(CalendarEntries::class)->update(holder(), $entry, ['title' => 'New'])->is_detached)->toBeFalse();
});

it('makes past entries read-only except for Manage:CalendarEntry holders', function () {
    $section = PortalSection::factory()->create();
    $admin = adminOf($section);
    $entry = CalendarEntry::factory()->create(['owner_section_id' => $section->id, 'date' => '2026-02-01']);
    $service = app(CalendarEntries::class);

    expect($entry->isPast())->toBeTrue();
    expect($service->canManageEntry($admin, $entry))->toBeFalse();
    expect(fn () => $service->update($admin, $entry, ['title' => 'x']))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->delete($admin, $entry))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->create($admin, data(['date' => '2026-02-01']), $section))->toThrow(InvalidArgumentException::class);

    expect($service->update(holder(), $entry, ['title' => 'Fixed'])->title)->toBe('Fixed');
});

it('validates title, venue and times', function () {
    $service = app(CalendarEntries::class);
    $user = holder();

    expect(fn () => $service->create($user, data(['title' => '']), null))->toThrow(ValidationException::class);
    expect(fn () => $service->create($user, data(['title' => str_repeat('a', 121)]), null))->toThrow(ValidationException::class);
    expect(fn () => $service->create($user, data(['venue' => str_repeat('a', 121)]), null))->toThrow(ValidationException::class);
    expect(fn () => $service->create($user, data(['starts_at' => '12:00', 'ends_at' => '11:00']), null))->toThrow(ValidationException::class);
});

it('deletes an entry', function () {
    $entry = CalendarEntry::factory()->create();

    app(CalendarEntries::class)->delete(holder(), $entry);

    expect(CalendarEntry::query()->count())->toBe(0);
});

it('unlinks a section from an entry but never the owner', function () {
    $owner = PortalSection::factory()->create();
    $other = PortalSection::factory()->create();
    $entry = app(CalendarEntries::class)->create(holder(), data(['section_ids' => [$other->id]]), $owner);
    $service = app(CalendarEntries::class);

    $service->unlinkSection(holder(), $entry, $other);

    expect($entry->sections()->pluck('portal_sections.id')->all())->toBe([$owner->id]);
    expect(fn () => $service->unlinkSection(holder(), $entry, $owner))->toThrow(InvalidArgumentException::class);
});

it('treats super_admin as a Manage:CalendarEntry holder once granted', function () {
    $role = Role::findOrCreate('super_admin', 'web');
    $role->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));
    $user = User::factory()->create()->assignRole($role);
    $entry = CalendarEntry::factory()->create(['owner_section_id' => PortalSection::factory()->create()->id]);

    expect(app(CalendarEntries::class)->canManageEntry($user, $entry))->toBeTrue();
    expect(app(CalendarEntries::class)->canCreateFor($user, null))->toBeTrue();
});

it('grants portal access with Manage:CalendarEntry alone', function () {
    $role = Role::create(['name' => 'calendar-manager']);
    $role->givePermissionTo(Permission::findOrCreate('Manage:CalendarEntry', 'web'));
    $user = User::factory()->create()->assignRole($role);

    expect($user->canAccessPanel(Filament::getPanel('portal')))->toBeTrue();
});
