<?php

namespace Tests\Feature\Rota\AssignmentNotesTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\PublicRota;
use App\Livewire\Portal\RotaBuildGrid;
use App\Models\CalendarModule;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaChangedNotification;
use App\Portal\Calendar\Modules\RotaModule;
use App\Portal\PortalTime;
use App\Portal\Rotas\PublishedRotaTable;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Shares\PublicShares;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    Notification::fake();
    $this->section = PortalSection::factory()->create();
    $this->rota = Rota::factory()->for($this->section, 'section')->create(['name' => 'Band rota']);
    $this->role = RotaRole::factory()->for($this->rota)->create(['name' => 'Drums']);
    $this->admin = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin']);
    Members::add($this->section, $this->admin, PortalRole::Admin);
    $this->james = User::factory()->create(['first_name' => 'James', 'last_name' => 'Lee']);
    Members::add($this->section, $this->james);
    $this->kim = User::factory()->create(['first_name' => 'Kim', 'last_name' => 'Ng']);
    Members::add($this->section, $this->kim);
    $this->date = RotaDate::factory()->for($this->rota)->on(PortalTime::today()->addDays(3)->format('Y-m-d'), 'Easter')->create();
    $this->builder = app(RotaBuilder::class);
});

function assignNote(string $name, ?string $note = null): RotaAssignment
{
    $a = test()->builder->assign(test()->date, test()->{$name}->person, test()->role);
    test()->builder->setNote($a, $note);

    return $a->fresh();
}

it('a note shows as "James (support back up)" on the published rota, the calendar module, the share page and the public rota', function () {
    assignNote('james', '  support back up ');
    app(RotaPublisher::class)->publish($this->rota);
    $this->rota->refresh();

    expect(PublishedRotaTable::for($this->rota)->rows->first()['cells']['Drums'][0])->toMatchArray(['name' => 'James Lee', 'note' => 'support back up']);

    $module = CalendarModule::query()->where('portal_section_id', $this->section->id)->where('kind', 'rota')->firstOrFail();
    $data = (new RotaModule)->forEntry($module, $this->date->entry);
    expect($data['rotas'][0]['roles'][0]['people'][0])->toMatchArray(['name' => 'James Lee', 'note' => 'support back up']);
    expect((new RotaModule)->render($module, $this->date->entry)->render())->toContain('James Lee')->toContain('· support back up');

    $share = app(PublicShares::class)->create($this->rota, $this->admin);
    $this->get('http://portal.hzk.test/share/'.$share->token)->assertOk()->assertSee('James Lee (support back up)', false);

    $public = app(PublicShares::class)->create($this->rota, $this->admin, 'public_rota');
    $guest = Members::add($this->section, Person::factory()->create(['first_name' => 'Gina', 'last_name' => 'Guest']));
    Livewire::test(PublicRota::class, ['token' => $public->token])->call('pick', $guest->id)->assertSeeInOrder(['James Lee', '(support back up)']);
});

it('a note over 80 characters is refused', function () {
    $a = $this->builder->assign($this->date, $this->james->person, $this->role);

    expect(fn () => $this->builder->setNote($a, str_repeat('x', 81)))->toThrow(InvalidArgumentException::class);
    $this->builder->setNote($a, str_repeat('x', 80));
    expect($a->fresh()->note)->toBe(str_repeat('x', 80));

    $this->builder->setNote($a, '   ');
    expect($a->fresh()->note)->toBeNull();
});

it('a note is escaped', function () {
    assignNote('james', '<b>loud</b>');
    app(RotaPublisher::class)->publish($this->rota);
    $share = app(PublicShares::class)->create($this->rota->refresh(), $this->admin);

    $this->get('http://portal.hzk.test/share/'.$share->token)->assertOk()
        ->assertSee('&lt;b&gt;loud&lt;/b&gt;', false)->assertDontSee('<b>loud</b>', false);
});

it('changing a note on a published rota is a pending change for that person only', function () {
    $a = assignNote('james');
    assignNote('kim');
    $publisher = app(RotaPublisher::class);
    $publisher->publish($this->rota);
    expect($publisher->pendingChanges($this->rota->fresh())->isEmpty())->toBeTrue();

    $this->builder->setNote($a, 'bring sticks');
    $changes = $publisher->pendingChanges($this->rota->fresh());
    expect($changes->isEmpty())->toBeFalse()
        ->and(collect([...$changes->added, ...$changes->removed])->pluck('person.id')->unique()->all())->toBe([$this->james->person_id]);

    Notification::fake();
    $publisher->publishChanges($this->rota->fresh());

    Notification::assertSentTo($this->james, RotaChangedNotification::class, fn ($n) => str_contains($n->toMail($this->james)->render(), 'bring sticks'));
    Notification::assertNothingSentTo($this->kim);
    expect($publisher->pendingChanges($this->rota->fresh())->isEmpty())->toBeTrue();
});

it('several people in one role all show', function () {
    assignNote('james', 'lead');
    assignNote('kim');
    app(RotaPublisher::class)->publish($this->rota);

    $cell = PublishedRotaTable::for($this->rota->refresh())->rows->first()['cells']['Drums'];
    expect(collect($cell)->pluck('name')->sort()->values()->all())->toBe(['James Lee', 'Kim Ng']);
});

it('the build grid saves a note for a manager only', function () {
    $a = $this->builder->assign($this->date, $this->james->person, $this->role);

    Livewire::actingAs($this->james)->test(RotaBuildGrid::class, ["rotaId" => $this->rota->id])->assertNotFound();

    Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('openPicker', $this->date->id.':'.$this->role->id)
        ->assertSee('Note for James Lee')
        ->call('saveNote', $a->id, ' hello ');
    expect($a->fresh()->note)->toBe('hello');

    Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('saveNote', $a->id, str_repeat('y', 81));
    expect($a->fresh()->note)->toBe('hello');

    $otherRota = Rota::factory()->for($this->section, 'section')->create();
    $foreign = RotaAssignment::query()->create(['rota_date_id' => RotaDate::factory()->for($otherRota)->on(PortalTime::today()->addDays(4)->format('Y-m-d'))->create()->id, 'person_id' => $this->kim->person_id]);
    Livewire::actingAs($this->admin)->test(RotaBuildGrid::class, ['rotaId' => $this->rota->id])
        ->call('saveNote', $foreign->id, 'nope')->assertNotFound();
});
