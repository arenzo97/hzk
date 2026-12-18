<div class="portal-build" x-data="{ dragging: false, t: null, init() { this.t = setInterval(() => { if (! this.dragging && ! document.hidden && ! $wire.openCell) $wire.$refresh() }, 5000) }, destroy() { clearInterval(this.t) } }">
    <div class="portal-build__top">
    <x-filament::section heading="Roles" description="The order here is the column order in the rota. Use the arrows, or drag a column heading." class="portal-build__roles">
        <p class="sr-only" role="status" aria-live="polite">{{ $announcement }}</p>
        <ul class="portal-roles">
            @forelse ($roles as $role)
                <li class="portal-roles__row" wire:key="role-{{ $role->id }}">
                    @if ($editingRoleId === $role->id)
                        <form class="portal-roles__edit" wire:submit="saveRole({{ $role->id }})">
                            <x-filament::input.wrapper>
                                <x-filament::input type="text" maxlength="120" wire:model="roleNames.{{ $role->id }}" aria-label="Role name" />
                            </x-filament::input.wrapper>
                            <x-portal.tag-input wire:model="roleTags.{{ $role->id }}" :suggestions="$suggestions" placeholder="Suggested tags" label="Suggested tags" />
                            <div class="portal-roles__actions">
                                <x-filament::button type="submit" size="sm">Save</x-filament::button>
                                <x-filament::link tag="button" type="button" color="gray" size="sm" wire:click="cancelEdit">Cancel</x-filament::link>
                            </div>
                        </form>
                    @else
                        <div class="portal-roles__summary">
                            <span class="portal-roles__name">{{ $role->name }}</span>
                            @foreach ($role->suggested_tags ?? [] as $tag)
                                <x-filament::badge size="sm" color="gray">{{ $tag }}</x-filament::badge>
                            @endforeach
                        </div>
                        <div class="portal-roles__actions">
                            @include('livewire.portal.partials.move-buttons', ['idPrefix' => 'role-'.$role->id, 'name' => $role->name, 'call' => 'moveRole('.$role->id, 'first' => $loop->first, 'last' => $loop->last])
                            <x-filament::icon-button icon="heroicon-m-pencil-square" label="Edit {{ $role->name }}" wire:click="editRole({{ $role->id }})" />
                            <x-filament::icon-button icon="heroicon-m-trash" color="danger" label="Remove {{ $role->name }}" wire:click="removeRole({{ $role->id }})" wire:confirm="Remove this role? Its assignments will be removed too." />
                        </div>
                    @endif
                </li>
            @empty
                <li class="portal-roles__empty">No roles — the rota will have a single People column.</li>
            @endforelse
        </ul>
        <form class="portal-roles__add" wire:submit="addRole" x-data="{ tagsEdited: false }" x-on:submit="tagsEdited = false" x-on:tags-edited="tagsEdited = true">
            <label for="new-role-name" class="portal-roles__label">Add a role</label>
            <x-filament::input.wrapper>
                <x-filament::input type="text" id="new-role-name" maxlength="120" wire:model="newRoleName" x-on:input="if (! tagsEdited) { const v = $event.target.value.trim().toLowerCase().slice(0, 30); $wire.newRoleTags = v === '' ? [] : [v] }" placeholder="Role name" />
            </x-filament::input.wrapper>
            <x-portal.tag-input wire:model="newRoleTags" :suggestions="$suggestions" placeholder="Suggested tags" label="New role tags" />
            <div><x-filament::button type="submit" size="sm">Add role</x-filament::button></div>
        </form>
    </x-filament::section>

    @if ($dates->isNotEmpty())
        <x-filament::section heading="Calendar">
        {{-- pick(): scroll to the date's row and move focus to its first control (or its date heading), so keyboard users land there. --}}
        <div class="portal-minical" role="group" aria-label="Rota status calendar" x-data="{ pick(id) { const row = document.getElementById('rota-date-' + id); if (! row) return; row.scrollIntoView({ behavior: 'smooth', block: 'center' }); const head = row.querySelector('th'); const target = row.querySelector('button') ?? head; if (target === head) head.tabIndex = -1; target?.focus({ preventScroll: true }); row.classList.add('is-highlighted'); setTimeout(() => row.classList.remove('is-highlighted'), 2000) } }">
            <div class="portal-minical__bar">
                <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
                <strong class="portal-month__title" aria-live="polite" aria-atomic="true">{{ $monthLabel }}</strong>
                <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
            </div>
            <div class="portal-minical__grid">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
                    <div class="portal-minical__dow">{{ $name }}</div>
                @endforeach
                @foreach ($weeks as $week)
                    @foreach ($week as $day)
                        @php($rotaDates = collect($day['entries'])->pluck('rotaDate')->filter()->values())
                        <div @class(['portal-minical__day', 'is-out' => ! $day['inMonth'], 'is-today' => $day['isToday'], 'is-past' => $day['isPast']]) wire:key="mini-{{ $day['date']->format('Y-m-d') }}">
                            @if ($rotaDates->isNotEmpty())
                                @php($statusNames = ['complete' => 'Complete', 'partial' => 'Incomplete', 'empty' => 'Not started'])
                                @php($dayName = $day['date']->format('l j F').', '.$rotaDates->map(fn ($rd) => (filled($rd->label) ? $rd->label.': ' : '').$statusNames[$statuses[$rd->id] ?? 'empty'])->implode('; '))
                                <button type="button" x-on:click="pick({{ $rotaDates->first()->id }})" title="{{ $rotaDates->map->label->implode(', ') }}" aria-label="{{ $dayName }}">
                                    {{ $day['date']->day }}
                                    @foreach ($rotaDates as $rotaDate)
                                        @include('livewire.portal.partials.rota-status-dot', ['status' => $statuses[$rotaDate->id] ?? 'empty'])
                                    @endforeach
                                </button>
                            @else
                                <span>{{ $day['date']->day }}</span>
                            @endif
                        </div>
                    @endforeach
                @endforeach
            </div>
        </div>
        </x-filament::section>
    @endif
    </div>

    <x-filament::section heading="Rota">
    @if ($dates->isEmpty())
        <p>No dates yet. Add some on the Calendar tab.</p>
    @else
        <div class="portal-build__scroll" tabindex="0" role="region" aria-label="Rota builder table">
            <table class="portal-build__table">
                <thead>
                    <tr x-sortable x-on:start="dragging = true" x-on:end="dragging = false; $wire.reorderRoleColumns($event.target.sortable.toArray())" data-sortable-animation-duration="150">
                        <th scope="col" class="portal-build__date">Date</th>
                        @foreach ($columns as $column)
                            @if ($column['role'] !== null)
                                <th scope="col" class="portal-build__colhead" wire:key="head-{{ $column['key'] }}" x-sortable-item="{{ $column['key'] }}"><span class="portal-build__grip" x-sortable-handle title="Drag to reorder" aria-hidden="true">⠿</span> {{ $column['label'] }}</th>
                            @else
                                <th scope="col" wire:key="head-{{ $column['key'] }}">{{ $column['label'] }}</th>
                            @endif
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($dates as $date)
                        @php($past = $date->date->format('Y-m-d') < $today)
                        @php($when = $date->date->format('D j M'))
                        <tr wire:key="date-{{ $date->id }}" id="rota-date-{{ $date->id }}" @class(['is-past' => $past])>
                            <th scope="row" class="portal-build__date">
                                @include('livewire.portal.partials.rota-status-dot', ['status' => $statuses[$date->id] ?? 'empty'])
                                {{ $date->date->format('D j M Y') }}@if ($date->entry?->starts_at) {{ substr((string) $date->entry->starts_at, 0, 5) }}@endif @if (filled($date->label)) <small>{{ $date->label }}</small>@endif
                                @unless ($past)
                                    <button type="button" class="portal-build__complete" wire:click="toggleComplete({{ $date->id }})" aria-label="{{ $date->completed_at ? 'Mark incomplete' : 'Mark complete' }}, {{ $when }}">{{ $date->completed_at ? 'Mark incomplete' : 'Mark complete' }}</button>
                                @endunless
                            </th>
                            @foreach ($columns as $column)
                                @php($roleKey = $column['key'])
                                @php($assigned = $date->assignments->filter(fn ($a) => (int) $a->rota_role_id === $roleKey))
                                @php($cell = ($column['role']?->name ?? 'People').', '.$when)
                                <td wire:key="cell-{{ $date->id }}-{{ $roleKey }}">
                                    <ul class="portal-build__people">
                                        @foreach ($assigned as $assignment)
                                            <li>
                                                {{ $assignment->person->name }}@if (filled($assignment->note)) <small>({{ $assignment->note }})</small>@endif
                                                @unless ($past)
                                                    <button type="button" class="portal-build__remove" wire:click="unassign({{ $date->id }}, {{ $roleKey ?: 'null' }}, {{ $assignment->person_id }})" aria-label="Remove {{ $assignment->person->name }} from {{ $cell }}">×</button>
                                                @endunless
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if (! $past && ($column['role'] !== null || $canAddToRoleless))
                                        <button type="button" class="portal-build__add" wire:click="openPicker('{{ $date->id }}:{{ $roleKey ?: 'none' }}')" aria-label="Add to {{ $cell }}">+ Add</button>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    </x-filament::section>

    @if ($groups !== null)
        @teleport('body')
        <div class="portal-build__modal" role="dialog" aria-modal="true" aria-labelledby="build-picker-purpose build-picker-title" x-data="{ q: '' }" x-on:keydown.escape.window="$wire.closePicker()" x-on:click.self="$wire.closePicker()" x-trap.noscroll.inert="true">
            <div class="portal-build__panel">
                <header>
                    <span id="build-picker-purpose" class="sr-only">Add a person:</span>
                    <h3 id="build-picker-title">{{ $pickerRole?->name ?? 'People' }} · {{ $pickerDate->date->format('D j M Y') }}</h3>
                    <button type="button" class="portal-build__close" wire:click="closePicker" aria-label="Close">×</button>
                </header>
                <label for="build-picker-search" class="portal-build__search-label">Search members</label>
                <input type="search" id="build-picker-search" x-model="q" x-init="if (! navigator.maxTouchPoints) $nextTick(() => $el.focus())" placeholder="Search">
                @php($assignedHere = $pickerDate->assignments->filter(fn ($a) => (int) $a->rota_role_id === (int) $pickerRole?->id))
                @if ($assignedHere->isNotEmpty())
                    <div class="portal-build__notes">
                        <h4>Notes</h4>
                        @foreach ($assignedHere as $assignment)
                            <label wire:key="note-{{ $assignment->id }}" x-data="{ note: {{ \Illuminate\Support\Js::from((string) $assignment->note) }} }">
                                <span>Note for {{ $assignment->person->name }}</span>
                                <input type="text" maxlength="80" x-model="note" placeholder="e.g. support back up" x-on:change="$wire.saveNote({{ $assignment->id }}, note)">
                            </label>
                        @endforeach
                    </div>
                @endif
                <div class="portal-build__list">
                    @php($sections = $groups['suggested']->isEmpty()
                        ? [['title' => null, 'rows' => $groups['others']]]
                        : [['title' => 'Suggested for '.$pickerRole->name.' ('.implode(', ', $pickerRole->suggested_tags ?? []).')', 'rows' => $groups['suggested']], ['title' => 'Everyone else', 'rows' => $groups['others']]])
                    @foreach ($sections as $section)
                        @if ($section['title'] !== null)
                            <h4>{{ $section['title'] }}</h4>
                        @endif
                        <ul>
                            @foreach ($section['rows'] as $candidate)
                                @php($status = $candidate['availability']?->value)
                                <li wire:key="pick-{{ $candidate['person']->id }}" x-show="q === '' || {{ \Illuminate\Support\Js::from(mb_strtolower($candidate['person']->name)) }}.includes(q.toLowerCase())">
                                    <button type="button" wire:click="assign({{ $pickerDate->id }}, {{ $pickerRole?->id ?: 'null' }}, {{ $candidate['person']->id }})">
                                        <span>{{ $candidate['person']->name }}</span>
                                        @foreach ($candidate['tags'] as $tag)
                                            <span class="portal-build__chip">{{ $tag }}</span>
                                        @endforeach
                                        @php($assumed = $status === null && $rota->availability_mode === \App\Enums\AvailabilityMode::UnavailableOnly)
                                        <span @class(['portal-build__badge', 'is-yes' => $status === 'available', 'is-no' => $status === 'unavailable']) @if ($assumed) title="Not set: counts as available" @endif>
                                            {{ $status === 'available' ? 'Available' : ($status === 'unavailable' ? '⚠ Unavailable' : ($assumed ? 'Not set' : 'No answer')) }}
                                        </span>
                                        @if ($candidate['viaPublicLink'])
                                            <span class="portal-build__public" title="Given through the public link"><x-filament::icon icon="heroicon-m-link" class="portal-build__public-icon" /><span class="sr-only">Given through the public link</span><span class="portal-build__public-text" aria-hidden="true">Public link</span></span>
                                        @endif
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endforeach
                </div>
            </div>
        </div>
        @endteleport
    @endif
</div>
