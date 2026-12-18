<div class="portal-cal-settings">
    <x-filament::section heading="Calendar modules" description="What this team adds to its calendar entries. Drag or use the arrows to reorder.">
        <p class="sr-only" role="status" aria-live="polite">{{ $announcement }}</p>
        <ul class="portal-cal-settings__list" x-sortable x-on:end="$wire.reorder($event.target.sortable.toArray())" data-sortable-animation-duration="150">
            @foreach ($modules as $module)
                @php($isRota = $module->kind === \App\Enums\CalendarModuleKind::Rota)
                @php($shared = $module->sharedWith->sortBy('sort'))
                <li class="portal-cal-settings__row" wire:key="module-{{ $module->id }}" x-sortable-item="{{ $module->id }}">
                    <span class="portal-cal-settings__handle" x-sortable-handle title="Drag to reorder" aria-hidden="true">⠿</span>
                    @include('livewire.portal.partials.move-buttons', ['idPrefix' => 'module-'.$module->id, 'name' => $module->name, 'call' => 'move('.$module->id, 'first' => $loop->first, 'last' => $loop->last])
                    @php($sharing = $shared->isEmpty() ? 'private' : 'shared with '.$shared->pluck('name')->join(', '))
                    <div class="portal-cal-settings__name">
                        <input type="text" value="{{ $module->name }}" maxlength="60" aria-label="Name of {{ $module->name }}"
                            @error('names.'.$module->id) aria-invalid="true" aria-describedby="module-{{ $module->id }}-error" @enderror
                            x-on:change="$wire.rename({{ $module->id }}, $event.target.value)" x-on:keydown.enter.prevent="$event.target.blur()">
                        <small>{{ $isRota ? 'Rota: shows the team\'s published rotas' : 'Text' }}</small>
                    </div>
                    @error('names.'.$module->id)
                        <p id="module-{{ $module->id }}-error" class="portal-cal-settings__error" role="alert">{{ $message }}</p>
                    @enderror
                    <div class="portal-cal-settings__share" wire:key="share-{{ $module->id }}"
                        x-data="{ open: false, selected: @js($shared->pluck('id')->map(fn ($id) => (string) $id)->values()) }"
                        x-on:keydown.escape.prevent.stop="if (open) { open = false; $refs.pill.focus() }"
                        x-on:click.outside="open = false" x-on:focusout="if (! $el.contains($event.relatedTarget)) open = false">
                        <x-filament::button type="button" size="sm" color="gray" outlined x-ref="pill"
                            :icon="$shared->isEmpty() ? 'heroicon-o-eye-slash' : 'heroicon-o-eye'"
                            x-bind:aria-expanded="open" aria-controls="share-{{ $module->id }}"
                            aria-label="{{ $shared->isEmpty() ? 'Private' : 'Shared' }}, sharing for {{ $module->name }}: {{ $sharing }}" title="{{ ucfirst($sharing) }}"
                            x-on:click="open = ! open; if (open) $nextTick(() => $refs.panel.querySelector('input')?.focus())">
                            {{ $shared->isEmpty() ? 'Private' : 'Shared' }}
                        </x-filament::button>
                        <div class="portal-cal-settings__options" id="share-{{ $module->id }}" x-ref="panel" x-show="open" x-cloak x-transition.opacity
                            role="group" aria-label="Share {{ $module->name }} with">
                            <p class="portal-cal-settings__options-title">Share with</p>
                            @forelse ($others as $other)
                                <label>
                                    <input type="checkbox" value="{{ $other->id }}" x-model="selected" x-on:change="$wire.share({{ $module->id }}, selected.map(Number))">
                                    {{ $other->name }}
                                </label>
                            @empty
                                <p>There are no other teams to share with.</p>
                            @endforelse
                        </div>
                    </div>
                    <div class="portal-cal-settings__delete-slot">
                        @unless ($isRota)
                            <x-filament::button type="button" size="sm" color="danger" outlined wire:click="delete({{ $module->id }})"
                                wire:confirm="Delete “{{ $module->name }}”? Its notes on every entry will be deleted." aria-label="Delete {{ $module->name }}">Delete</x-filament::button>
                        @endunless
                    </div>
                </li>
            @endforeach
        </ul>

        <label for="new-module-name" class="portal-cal-settings__add-label">Add a module</label>
        <form class="portal-cal-settings__add" x-data="{ name: '' }" x-on:submit.prevent="$wire.addModule(name).then(() => name = '')">
            <input type="text" id="new-module-name" @error('name') aria-invalid="true" aria-describedby="new-module-error" @enderror x-model="name" maxlength="60" placeholder="e.g. Setlist">
            <x-filament::button type="submit" icon="heroicon-o-plus">Add module</x-filament::button>
        </form>
        @error('name')
            <p id="new-module-error" class="portal-cal-settings__error" role="alert">{{ $message }}</p>
        @enderror
    </x-filament::section>
</div>
