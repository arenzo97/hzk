<div class="portal-build" x-data="{ dragging: false }" x-init="setInterval(() => { if (! dragging && ! document.hidden && ! $wire.openCell) $wire.$refresh() }, 5000)">
    <section class="portal-build__roles">
        <h3>Roles</h3>
        @foreach ($roles as $role)
            <div class="portal-build__role" wire:key="role-{{ $role->id }}">
                <input type="text" maxlength="120" wire:model="roleNames.{{ $role->id }}" aria-label="Role name">
                <input type="text" wire:model="roleTags.{{ $role->id }}" placeholder="Suggested tags, comma separated" aria-label="Suggested tags">
                <button type="button" wire:click="saveRole({{ $role->id }})">Save</button>
                <button type="button" wire:click="removeRole({{ $role->id }})" wire:confirm="Remove this role? Its assignments will be removed too.">Remove</button>
            </div>
        @endforeach
        <form class="portal-build__role" wire:submit="addRole" x-data="{ tagsEdited: false }" x-on:submit="tagsEdited = false">
            <input type="text" maxlength="120" wire:model="newRoleName" x-on:input="if (! tagsEdited) { $wire.newRoleTags = $event.target.value.trim().toLowerCase() }" placeholder="New role" aria-label="New role name">
            <input type="text" wire:model="newRoleTags" x-on:input="tagsEdited = true" placeholder="Suggested tags, comma separated" aria-label="New role tags">
            <button type="submit">Add role</button>
        </form>
    </section>

    @if ($dates->isEmpty())
        <p>No dates yet. Add some on the Calendar tab.</p>
    @else
        <div class="portal-build__scroll">
            <table class="portal-build__table">
                <thead>
                    <tr x-sortable x-on:start="dragging = true" x-on:end="dragging = false; $wire.reorderRoleColumns($event.target.sortable.toArray())" data-sortable-animation-duration="150">
                        <th scope="col">Date</th>
                        @foreach ($columns as $column)
                            @if ($column['role'] !== null)
                                <th scope="col" class="portal-build__colhead" wire:key="head-{{ $column['key'] }}" x-sortable-item="{{ $column['key'] }}" x-sortable-handle title="Drag to reorder">⠿ {{ $column['label'] }}</th>
                            @else
                                <th scope="col" wire:key="head-{{ $column['key'] }}">{{ $column['label'] }}</th>
                            @endif
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($dates as $date)
                        @php($past = $date->date->format('Y-m-d') < $today)
                        <tr wire:key="date-{{ $date->id }}" @class(['is-past' => $past])>
                            <th scope="row">{{ $date->date->format('D j M Y') }}@if (filled($date->label)) <small>{{ $date->label }}</small>@endif</th>
                            @foreach ($columns as $column)
                                @php($roleKey = $column['key'])
                                @php($assigned = $date->assignments->filter(fn ($a) => (int) $a->rota_role_id === $roleKey))
                                <td wire:key="cell-{{ $date->id }}-{{ $roleKey }}">
                                    <ul class="portal-build__people">
                                        @foreach ($assigned as $assignment)
                                            <li>
                                                {{ $assignment->user->name }}
                                                @unless ($past)
                                                    <button type="button" wire:click="unassign({{ $date->id }}, {{ $roleKey ?: 'null' }}, {{ $assignment->user_id }})" aria-label="Remove {{ $assignment->user->name }}">×</button>
                                                @endunless
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if (! $past && ($column['role'] !== null || $canAddToRoleless))
                                        <button type="button" class="portal-build__add" wire:click="openPicker('{{ $date->id }}:{{ $roleKey ?: 'none' }}')">+ Add</button>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($groups !== null)
        @teleport('body')
        <div class="portal-build__modal" role="dialog" aria-modal="true" aria-label="Add a person" x-data="{ q: '' }" x-on:keydown.escape.window="$wire.closePicker()" x-on:click.self="$wire.closePicker()" x-trap.noscroll="true">
            <div class="portal-build__panel">
                <header>
                    <h3>{{ $pickerRole?->name ?? 'People' }} · {{ $pickerDate->date->format('D j M Y') }}</h3>
                    <button type="button" class="portal-build__close" wire:click="closePicker" aria-label="Close">×</button>
                </header>
                <input type="search" x-model="q" x-init="$el.focus()" placeholder="Search" aria-label="Search members">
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
                                <li wire:key="pick-{{ $candidate['user']->id }}" x-show="q === '' || {{ \Illuminate\Support\Js::from(mb_strtolower($candidate['user']->name)) }}.includes(q.toLowerCase())">
                                    <button type="button" wire:click="assign({{ $pickerDate->id }}, {{ $pickerRole?->id ?: 'null' }}, {{ $candidate['user']->id }})">
                                        <span>{{ $candidate['user']->name }}</span>
                                        @foreach ($candidate['tags'] as $tag)
                                            <span class="portal-build__chip">{{ $tag }}</span>
                                        @endforeach
                                        <span @class(['portal-build__badge', 'is-yes' => $status === 'available', 'is-no' => $status === 'unavailable'])>
                                            {{ $status === 'available' ? 'Available' : ($status === 'unavailable' ? '⚠ Unavailable' : 'No answer') }}
                                        </span>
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
