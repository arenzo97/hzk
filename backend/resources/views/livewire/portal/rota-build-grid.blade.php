<div wire:poll.5s.visible class="portal-build">
    <section class="portal-build__roles">
        <h3>Roles</h3>
        @foreach ($roles as $role)
            <div class="portal-build__role" wire:key="role-{{ $role->id }}">
                <input type="text" maxlength="120" wire:model="roleNames.{{ $role->id }}" aria-label="Role name">
                <input type="text" wire:model="roleTags.{{ $role->id }}" placeholder="Suggested tags, comma separated" aria-label="Suggested tags">
                <button type="button" wire:click="saveRole({{ $role->id }})">Save</button>
                <button type="button" wire:click="moveRole({{ $role->id }}, -1)" aria-label="Move up" @disabled($loop->first)>↑</button>
                <button type="button" wire:click="moveRole({{ $role->id }}, 1)" aria-label="Move down" @disabled($loop->last)>↓</button>
                <button type="button" wire:click="removeRole({{ $role->id }})" wire:confirm="Remove this role? Its assignments will be removed too.">Remove</button>
            </div>
        @endforeach
        <form class="portal-build__role" wire:submit="addRole">
            <input type="text" maxlength="120" wire:model="newRoleName" placeholder="New role" aria-label="New role name">
            <input type="text" wire:model="newRoleTags" placeholder="Suggested tags, comma separated" aria-label="New role tags">
            <button type="submit">Add role</button>
        </form>
    </section>

    @if ($dates->isEmpty())
        <p>No dates yet. Add some on the Calendar tab.</p>
    @else
        <div class="portal-build__scroll">
            <table class="portal-build__table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        @foreach ($columns as $column)
                            <th scope="col">{{ $column['label'] }}</th>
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
                                        @if ($openCell === $date->id.':'.($roleKey ?: 'none'))
                                            <div class="portal-build__picker" x-data="{ q: '' }" x-on:keydown.escape="$wire.closePicker()">
                                                <input type="search" x-model="q" x-init="$el.focus()" placeholder="Search" aria-label="Search members">
                                                <ul>
                                                    @foreach ($candidates as $candidate)
                                                        @php($status = $candidate['availability']?->value)
                                                        <li x-show="q === '' || {{ \Illuminate\Support\Js::from(mb_strtolower($candidate['user']->name)) }}.includes(q.toLowerCase())">
                                                            <button type="button" wire:click="assign({{ $date->id }}, {{ $roleKey ?: 'null' }}, {{ $candidate['user']->id }})">
                                                                <span>{{ $candidate['user']->name }}</span>
                                                                @foreach ($candidate['tags'] as $tag)
                                                                    <span class="portal-build__chip">{{ $tag }}</span>
                                                                @endforeach
                                                                @if ($candidate['matches'] > 0)
                                                                    <span class="portal-build__match">{{ $candidate['matches'] }} {{ \Illuminate\Support\Str::plural('match', $candidate['matches']) }}</span>
                                                                @endif
                                                                <span @class(['portal-build__badge', 'is-yes' => $status === 'available', 'is-no' => $status === 'unavailable'])>
                                                                    {{ $status === 'available' ? 'Available' : ($status === 'unavailable' ? '⚠ Unavailable' : 'No answer') }}
                                                                </span>
                                                            </button>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                                <button type="button" class="portal-build__close" wire:click="closePicker" aria-label="Close">×</button>
                                            </div>
                                        @else
                                            <button type="button" class="portal-build__add" wire:click="openPicker('{{ $date->id }}:{{ $roleKey ?: 'none' }}')">+ Add</button>
                                        @endif
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
