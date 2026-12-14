<div class="portal-cal-settings">
    <x-filament::section heading="Calendar modules" description="What this team adds to its calendar entries. Drag to reorder.">
        <ul class="portal-cal-settings__list" x-sortable x-on:end="$wire.reorder($event.target.sortable.toArray())" data-sortable-animation-duration="150">
            @foreach ($modules as $module)
                @php($isRota = $module->kind === \App\Enums\CalendarModuleKind::Rota)
                @php($shared = $module->sharedWith->sortBy('sort'))
                <li class="portal-cal-settings__row" wire:key="module-{{ $module->id }}" x-sortable-item="{{ $module->id }}">
                    <span class="portal-cal-settings__handle" x-sortable-handle title="Drag to reorder" aria-hidden="true">⠿</span>
                    <div class="portal-cal-settings__name">
                        <input type="text" value="{{ $module->name }}" maxlength="60" aria-label="Name of {{ $module->name }}"
                            x-on:change="$wire.rename({{ $module->id }}, $event.target.value)" x-on:keydown.enter.prevent="$event.target.blur()">
                        <small>{{ $isRota ? 'Rota: shows the team\'s published rotas' : 'Text' }}</small>
                    </div>
                    <details class="portal-cal-settings__share" x-data="{ selected: @js($shared->pluck('id')->map(fn ($id) => (string) $id)->values()) }">
                        <summary>{{ $shared->isEmpty() ? 'Private' : 'Shared with '.$shared->pluck('name')->join(', ') }}</summary>
                        <div class="portal-cal-settings__options">
                            @forelse ($others as $other)
                                <label>
                                    <input type="checkbox" value="{{ $other->id }}" x-model="selected" x-on:change="$wire.share({{ $module->id }}, selected.map(Number))">
                                    {{ $other->name }}
                                </label>
                            @empty
                                <p>There are no other teams to share with.</p>
                            @endforelse
                        </div>
                    </details>
                    @unless ($isRota)
                        <button type="button" class="portal-cal-settings__delete" wire:click="delete({{ $module->id }})"
                            wire:confirm="Delete “{{ $module->name }}”? Its notes on every entry will be deleted." aria-label="Delete {{ $module->name }}">Delete</button>
                    @endunless
                </li>
            @endforeach
        </ul>

        <form class="portal-cal-settings__add" x-data="{ name: '' }" x-on:submit.prevent="$wire.addModule(name).then(() => name = '')">
            <input type="text" x-model="name" maxlength="60" placeholder="e.g. Setlist" aria-label="New module name">
            <x-filament::button type="submit" icon="heroicon-o-plus">Add module</x-filament::button>
        </form>
        @error('name')
            <p class="portal-cal-settings__error">{{ $message }}</p>
        @enderror
    </x-filament::section>
</div>
