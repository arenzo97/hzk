@php($holiday = $entry->type === \App\Enums\CalendarEntryType::Holiday)
<header>
    <h3>{{ $entry->title }}</h3>
    <button type="button" class="portal-build__close" wire:click="closeEntry" aria-label="Close">×</button>
</header>
<dl class="portal-cal__details">
    <div><dt>Date</dt><dd>{{ $entry->date->format('l j F Y') }}</dd></div>
    @if (filled($time = \App\Livewire\Portal\SectionCalendar::timeLabel($entry)))
        <div><dt>Time</dt><dd>{{ $time }}</dd></div>
    @endif
    @if (filled($entry->venue))
        <div><dt>Venue</dt><dd>{{ $entry->venue }}</dd></div>
    @endif
    <div>
        <dt>Teams</dt>
        <dd>
            @if ($holiday)
                <span class="portal-cal__holiday">(holiday)</span>
            @else
                @foreach (\App\Livewire\Portal\SectionCalendar::teams($entry) as $team)
                    <span class="portal-cal__badge">{{ $team->name }}</span>
                @endforeach
            @endif
        </dd>
    </div>
</dl>

@if ($this->editTeamEntryAction->isVisible() || $this->canShareAgenda())
    <div class="portal-cal__entry-actions">
        @if ($this->editTeamEntryAction->isVisible())
            {{ $this->editTeamEntryAction }}
            {{ $this->deleteTeamEntryAction }}
        @endif
        @if ($this->canShareAgenda())
            <x-filament::button size="sm" color="gray" icon="heroicon-o-share" wire:click="mountAction('shareDay', { entry: {{ $entry->id }} })">Share this day</x-filament::button>
        @endif
    </div>
@endif

<div class="portal-cal__blocks">
    @foreach ($blocks as $block)
        @php($module = $block['module'])
        <section class="portal-cal__block" wire:key="block-{{ $module->id }}">
            @unless ($block['own'])
                <p class="portal-cal__shared">Shared by {{ $block['team']->name }}</p>
            @endunless

            @if ($block['editable'] && $editingModuleId === $module->id)
                <h4>{{ $module->name }}</h4>
                {{ $this->textForm }}
                <div class="portal-cal__edit-actions">
                    <x-filament::button size="sm" wire:click="saveEditing">Save</x-filament::button>
                    <x-filament::button size="sm" color="gray" wire:click="cancelEdit">Cancel</x-filament::button>
                </div>
            @else
                @if ($block['data'] !== null)
                    @include('portal.calendar.modules.'.$module->kind->value, ['module' => $module, 'me' => $me ?? null] + $block['data'])
                @else
                    <h4>{{ $module->name }}</h4>
                    <p class="portal-cal__nothing">Nothing yet.</p>
                @endif
                @if ($block['editable'])
                    <button type="button" class="portal-cal__edit" wire:click="editText({{ $module->id }})">Edit {{ $module->name }}</button>
                @endif
            @endif
        </section>
    @endforeach

    @if ($blocks === [] && ! $holiday)
        <p class="portal-cal__nothing">No notes for this entry.</p>
    @endif
</div>
