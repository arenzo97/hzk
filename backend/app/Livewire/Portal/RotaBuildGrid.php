<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Models\Person;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaRole;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaCalendar;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Tags;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Managers' build grid: dates x roles with assignments, plus the roles editor. */
class RotaBuildGrid extends Component
{
    #[Locked]
    public int $rotaId = 0;

    /** @var array<int, string> */
    public array $roleNames = [];

    /** @var array<int, list<string>> */
    public array $roleTags = [];

    /** @var array<string, true> Role fields edited locally and not yet saved: "n<id>" (name), "t<id>" (tags). */
    public array $dirty = [];

    /** The open picker cell, "{dateId}:{roleId|none}"; held on the server so polls keep it open. */
    #[Locked]
    public ?string $openCell = null;

    /** The mini calendar's month, "Y-m"; null until first render picks the first upcoming date's month. */
    #[Locked]
    public ?string $month = null;

    /** The role row open for editing; only one at a time. */
    #[Locked]
    public ?int $editingRoleId = null;

    /** What the status region says after a change, e.g. "Sound moved to position 1 of 3" or "Ana added to Sound, Sun 14 Dec". */
    #[Locked]
    public string $announcement = '';

    public string $newRoleName = '';

    /** @var list<string> */
    public array $newRoleTags = [];

    public function mount(int $rotaId): void
    {
        $this->rotaId = $rotaId;
        $rota = $this->requireManager();
        $this->loadRoles($rota);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    /** Re-resolved on every call through the user's visible sections; only managers get through. */
    private function requireManager(): Rota
    {
        $rota = Rota::query()->with('section')->find($this->rotaId);
        abort_if($rota === null, 404);

        $section = app(SectionDirectory::class)->findForUser($this->user(), $rota->section->slug);
        abort_unless(app(RotaDirectory::class)->visibleTo($this->user(), $section)->contains('id', $rota->getKey()), 404);
        abort_unless(app(SectionDirectory::class)->canManageRotas($this->user(), $section), 403);

        return $rota;
    }

    public function updatedRoleNames(mixed $value, string $key): void
    {
        $this->dirty['n'.$key] = true;
    }

    public function updatedRoleTags(mixed $value, string $key): void
    {
        $this->dirty['t'.$key] = true;
    }

    /** Refresh from the database, keeping fields edited locally; adds new roles and drops removed ones. */
    private function syncRoles(Rota $rota): void
    {
        $roles = $rota->roles()->orderBy('sort')->orderBy('id')->get();
        $names = [];
        $tags = [];

        foreach ($roles as $role) {
            $names[$role->id] = isset($this->dirty['n'.$role->id]) ? ($this->roleNames[$role->id] ?? $role->name) : $role->name;
            $tags[$role->id] = isset($this->dirty['t'.$role->id]) ? ($this->roleTags[$role->id] ?? []) : array_values($role->suggested_tags ?? []);
        }

        $this->roleNames = $names;
        $this->roleTags = $tags;
        $this->dirty = array_intersect_key($this->dirty, array_flip(array_merge(
            $roles->map(fn ($r) => 'n'.$r->id)->all(),
            $roles->map(fn ($r) => 't'.$r->id)->all(),
        )));
    }

    private function loadRoles(Rota $rota): void
    {
        $this->dirty = [];
        $this->roleNames = [];
        $this->roleTags = [];

        foreach ($rota->roles()->orderBy('sort')->orderBy('id')->get() as $role) {
            $this->roleNames[$role->id] = $role->name;
            $this->roleTags[$role->id] = array_values($role->suggested_tags ?? []);
        }
    }

    private function role(Rota $rota, int $id): RotaRole
    {
        return $rota->roles()->whereKey($id)->first() ?? abort(404);
    }

    private function refuse(string $message): void
    {
        Notification::make()->danger()->title($message)->send();
    }

    public function assign(int $dateId, ?int $roleId, int $personId): void
    {
        $rota = $this->requireManager();

        try {
            $date = $rota->dates()->whereKey($dateId)->first() ?? abort(404);
            $role = $roleId ? $this->role($rota, $roleId) : null;
            $person = $rota->section->members()->whereKey($personId)->first()
                ?? throw new InvalidArgumentException('Only members of the section can be assigned.');

            app(RotaBuilder::class)->assign($date, $person, $role);
            $this->openCell = null;
            $this->announcement = $person->name.' added'.($role ? ' to '.$role->name : '').', '.$date->date->format('D j M');
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }
    }

    public function unassign(int $dateId, ?int $roleId, int $personId): void
    {
        $rota = $this->requireManager();

        try {
            $date = $rota->dates()->whereKey($dateId)->first() ?? abort(404);
            $role = $roleId ? $this->role($rota, $roleId) : null;

            $person = Person::query()->find($personId) ?? abort(404);
            app(RotaBuilder::class)->unassign($date, $person, $role);
            $this->announcement = $person->name.' removed'.($role ? ' from '.$role->name : '').', '.$date->date->format('D j M');
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }
    }

    public function saveNote(int $assignmentId, string $note): void
    {
        $rota = $this->requireManager();

        $assignment = RotaAssignment::query()
            ->whereKey($assignmentId)
            ->whereHas('date', fn ($q) => $q->where('rota_id', $rota->getKey()))
            ->first() ?? abort(404);

        try {
            app(RotaBuilder::class)->setNote($assignment, $note);
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }
    }

    public function toggleComplete(int $dateId): void
    {
        $rota = $this->requireManager();

        try {
            $date = $rota->dates()->whereKey($dateId)->first() ?? abort(404);
            $complete = $date->completed_at === null;
            app(RotaBuilder::class)->setComplete($date, $complete);
            $this->announcement = $date->date->format('D j M').' marked '.($complete ? 'complete' : 'incomplete');
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }
    }

    public function previousMonth(): void
    {
        $this->requireManager();
        $this->month = $this->monthStart()->subMonth()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->requireManager();
        $this->month = $this->monthStart()->addMonth()->format('Y-m');
    }

    private function monthStart(): CarbonImmutable
    {
        $month = $this->month !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1
            ? $this->month
            : PortalTime::today()->format('Y-m');

        return CarbonImmutable::createFromFormat('!Y-m', $month, PortalTime::timezone());
    }

    public function openPicker(string $cell): void
    {
        $rota = $this->requireManager();
        $this->openCell = null;

        if (preg_match('/^(\d+):(\d+|none)$/', $cell, $m) !== 1) {
            return;
        }

        $date = $rota->dates()->whereKey((int) $m[1])->first();

        if ($date === null || $date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            return;
        }

        if ($m[2] === 'none' ? $rota->roles()->exists() : ! $rota->roles()->whereKey((int) $m[2])->exists()) {
            return;
        }

        $this->openCell = $cell;
    }

    public function closePicker(): void
    {
        $this->requireManager();
        $this->openCell = null;
    }

    public function addRole(): void
    {
        $rota = $this->requireManager();

        if (trim($this->newRoleName) === '') {
            $this->refuse('Give the role a name.');

            return;
        }

        app(RotaBuilder::class)->addRole($rota, mb_substr($this->newRoleName, 0, 120), $this->newRoleTags);
        $this->newRoleName = '';
        $this->newRoleTags = [];
        $this->loadRoles($rota);
    }

    public function editRole(int $roleId): void
    {
        $rota = $this->requireManager();
        $role = $this->role($rota, $roleId);

        unset($this->dirty['n'.$roleId], $this->dirty['t'.$roleId]);
        $this->roleNames[$roleId] = $role->name;
        $this->roleTags[$roleId] = array_values($role->suggested_tags ?? []);
        $this->editingRoleId = $roleId;
    }

    public function cancelEdit(): void
    {
        $rota = $this->requireManager();

        if ($this->editingRoleId !== null) {
            unset($this->dirty['n'.$this->editingRoleId], $this->dirty['t'.$this->editingRoleId]);
        }

        $this->editingRoleId = null;
        $this->syncRoles($rota);
    }

    public function saveRole(int $roleId): void
    {
        $rota = $this->requireManager();
        $role = $this->role($rota, $roleId);
        $name = trim($this->roleNames[$roleId] ?? '');

        if ($name === '') {
            $this->refuse('Give the role a name.');

            return;
        }

        app(RotaBuilder::class)->updateRole($role, mb_substr($name, 0, 120), (array) ($this->roleTags[$roleId] ?? []));
        unset($this->dirty['n'.$roleId], $this->dirty['t'.$roleId]);

        if ($this->editingRoleId === $roleId) {
            $this->editingRoleId = null;
        }

        $this->syncRoles($rota);
    }

    /** @param  array<int, mixed>  $roleIds Header order after a drag; ids of other rotas and the roleless column (0) are ignored. */
    public function reorderRoleColumns(array $roleIds): void
    {
        $rota = $this->requireManager();
        $current = $rota->roles()->orderBy('sort')->orderBy('id')->pluck('id')->all();
        $ordered = array_values(array_unique(array_filter(
            array_map('intval', $roleIds),
            fn (int $id): bool => in_array($id, $current, true),
        )));

        app(RotaBuilder::class)->reorderRoles($rota, array_merge($ordered, array_values(array_diff($current, $ordered))));
        $this->syncRoles($rota);
    }

    /** The keyboard and single-tap alternative to dragging a column: moves one role up/left (-1) or down/right (1). */
    public function moveRole(int $roleId, int $by): void
    {
        $rota = $this->requireManager();
        $role = $this->role($rota, $roleId);
        $ids = $rota->roles()->orderBy('sort')->orderBy('id')->pluck('id')->all();
        $from = (int) array_search($role->id, $ids, true);
        $to = $from + ($by < 0 ? -1 : 1);

        if ($to < 0 || $to >= count($ids)) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
        app(RotaBuilder::class)->reorderRoles($rota, $ids);
        $this->announcement = $role->name.' moved to position '.($to + 1).' of '.count($ids);
        $this->syncRoles($rota);
    }

    public function removeRole(int $roleId): void
    {
        $rota = $this->requireManager();

        app(RotaBuilder::class)->removeRole($this->role($rota, $roleId));

        if ($this->editingRoleId === $roleId) {
            $this->editingRoleId = null;
        }

        $this->loadRoles($rota);
    }

    public function render(): View
    {
        $rota = $this->requireManager();
        $builder = app(RotaBuilder::class);
        $roles = $rota->roles()->orderBy('sort')->orderBy('id')->get();
        $dates = $rota->dates()->with('assignments.person')->get();
        $today = PortalTime::today()->format('Y-m-d');

        $columns = $roles->map(fn (RotaRole $r) => ['role' => $r, 'key' => $r->id, 'label' => $r->name])->all();

        if ($roles->isEmpty()) {
            $columns = [['role' => null, 'key' => 0, 'label' => 'People']];
        } elseif ($builder->hasRolelessAssignments($rota)) {
            $columns[] = ['role' => null, 'key' => 0, 'label' => 'People (no role)'];
        }

        $this->syncRoles($rota);

        if ($this->editingRoleId !== null && ! $roles->contains('id', $this->editingRoleId)) {
            $this->editingRoleId = null;
        }

        if ($this->month === null) {
            $upcoming = $dates->first(fn ($d) => $d->date->format('Y-m-d') >= $today) ?? $dates->last();
            $this->month = ($upcoming?->date ?? PortalTime::today())->format('Y-m');
        }

        $start = $this->monthStart();
        $weeks = app(RotaCalendar::class)->month($rota, $start->year, $start->month);

        $groups = null;
        $pickerRole = null;
        $pickerDate = null;

        if ($this->openCell !== null) {
            [$dateId, $roleKey] = explode(':', $this->openCell);
            $date = $dates->firstWhere('id', (int) $dateId);
            $role = $roles->firstWhere('id', (int) $roleKey);

            if ($date !== null && $date->date->format('Y-m-d') >= $today && ($role !== null || $roles->isEmpty())) {
                $groups = $builder->candidateGroups($rota, $date, $role);
                $pickerRole = $role;
                $pickerDate = $date;
            } else {
                $this->openCell = null;
            }
        }

        return view('livewire.portal.rota-build-grid', [
            'rota' => $rota,
            'suggestions' => Tags::suggestionsFor($rota->section),
            'roles' => $roles,
            'announcement' => $this->announcement,
            'dates' => $dates,
            'columns' => $columns,
            'groups' => $groups,
            'pickerRole' => $pickerRole,
            'pickerDate' => $pickerDate,
            'canAddToRoleless' => $roles->isEmpty(),
            'today' => $today,
            'statuses' => $builder->dateStatus($rota),
            'weeks' => $weeks,
            'monthLabel' => $start->format('F Y'),
        ]);
    }
}
