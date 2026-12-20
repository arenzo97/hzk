{{-- Focus requests after the settings drawer closes or an entry is deleted (the trigger is gone or hidden by then). --}}
<div class="portal-cal" x-data x-on:portal-focus.window="setTimeout(() => document.getElementById($event.detail.id)?.focus(), 0)">
    <div class="portal-cal__bar">
        <div class="portal-cal__switch" role="group" aria-label="Calendar view">
            <button type="button" wire:click="$set('view', 'agenda')" aria-pressed="{{ $view === 'agenda' ? 'true' : 'false' }}" @if ($view === 'agenda') id="calendar-view-current" @endif @class(['is-active' => $view === 'agenda'])>Agenda</button>
            <button type="button" wire:click="$set('view', 'month')" aria-pressed="{{ $view === 'month' ? 'true' : 'false' }}" @if ($view === 'month') id="calendar-view-current" @endif @class(['is-active' => $view === 'month'])>Month</button>
        </div>
        @if ($view === 'agenda')
            <label class="portal-cal__past"><input type="checkbox" wire:model.live="showPast"> Show past</label>
        @endif
        <div class="portal-cal__tools">
            @if ($this->newEntryAction->isVisible())
                {{ $this->newEntryAction }}
            @endif
            @if ($this->canManageSettings() || $this->canShareAgenda())
                <x-filament::dropdown placement="bottom-end">
                    <x-slot name="trigger">
                        <x-filament::icon-button id="calendar-options-trigger" icon="heroicon-m-ellipsis-vertical" color="gray" label="More calendar options" />
                    </x-slot>
                    <x-filament::dropdown.list>
                        @if ($this->canShareAgenda())
                            <x-filament::dropdown.list.item icon="heroicon-o-share" wire:click="mountAction('shareAgenda')">Share agenda</x-filament::dropdown.list.item>
                            <x-filament::dropdown.list.item icon="heroicon-o-link" wire:click="mountAction('agendaLinks')">Shared agenda links</x-filament::dropdown.list.item>
                        @endif
                        @if ($this->canManageSettings())
                            <x-filament::dropdown.list.item icon="heroicon-o-cog-6-tooth" wire:click="openSettings">Calendar settings</x-filament::dropdown.list.item>
                        @endif
                    </x-filament::dropdown.list>
                </x-filament::dropdown>
            @endif
        </div>
    </div>

    @if ($agenda !== null)
        @if ($agenda['months']->isEmpty())
            <p class="portal-cal__empty">{{ $showPast ? 'No past entries.' : 'Nothing on the calendar yet.' }}</p>
        @else
            @foreach ($agenda['months'] as $monthKey => $entries)
                <h2 class="portal-cal__month" wire:key="month-{{ $monthKey }}">{{ $entries->first()->date->format('F Y') }}</h2>
                <ul class="portal-cal__list">
                    @foreach ($entries as $entry)
                        @include('livewire.portal.partials.calendar-agenda-card', ['entry' => $entry, 'blocks' => $agenda['blocks'][$entry->id] ?? []])
                    @endforeach
                </ul>
            @endforeach

            @if ($agenda['hasMore'])
                <x-filament::button color="gray" wire:click="loadMore" class="portal-cal__more">Load more</x-filament::button>
            @endif
        @endif
    @else
        <div class="portal-month">
            <div class="portal-month__bar">
                <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
                <strong class="portal-month__title" aria-live="polite" aria-atomic="true">{{ $monthLabel }}</strong>
                <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
            </div>

            <div class="portal-month__grid portal-cal__full">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
                    <div class="portal-month__dow" aria-hidden="true">{{ $name }}</div>
                @endforeach

                @foreach ($grid['weeks'] as $week)
                    @foreach ($week as $day)
                        <div @class([
                            'portal-month__day',
                            'is-out' => ! $day['inMonth'],
                            'is-past' => $day['isPast'],
                            'is-today' => $day['isToday'],
                        ]) wire:key="day-{{ $day['date']->format('Y-m-d') }}">
                            <div class="portal-month__cell portal-month__cell--static">
                                <span class="portal-month__number">{{ $day['date']->day }}</span>
                                @foreach ($day['entries'] as $entry)
                                    @php($time = $entry->starts_at ? substr((string) $entry->starts_at, 0, 5) : null)
                                    @php($chip = $grid['chips'][$entry->id] ?? ['you' => null, 'preview' => null])
                                    <button type="button" wire:key="chip-{{ $entry->id }}" wire:click="openEntry({{ $entry->id }})"
                                        @class(['portal-month__chip', 'portal-month__chip--detail', 'is-on' => $entry->type !== \App\Enums\CalendarEntryType::Holiday])>
                                        <span class="sr-only">{{ $day['date']->format('l j F') }}, </span>
                                        <span class="portal-month__head">
                                            @if ($time)<span class="portal-month__time">{{ $time }}</span>@endif
                                            <span class="portal-month__label">{{ $entry->title }}</span>
                                        </span>
                                        @if (filled($entry->venue))<span class="portal-month__venue">{{ $entry->venue }}</span>@endif
                                        @if ($chip['you'])<span class="portal-month__you is-me">{{ $chip['you'] }}</span>@endif
                                        @if ($chip['preview'])<span class="portal-month__preview">{{ $chip['preview'] }}</span>@endif
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                @endforeach
            </div>

            <div class="portal-cal__mini">
                <div class="portal-cal__mini-grid" role="group" aria-label="{{ $monthLabel }}">
                    @foreach (['M', 'T', 'W', 'T', 'F', 'S', 'S'] as $name)
                        <div class="portal-cal__mini-dow" aria-hidden="true">{{ $name }}</div>
                    @endforeach
                    @foreach ($grid['weeks'] as $week)
                        @foreach ($week as $day)
                            @if (! $day['inMonth'])
                                <div class="portal-cal__mini-day is-out" aria-hidden="true" wire:key="mini-{{ $day['date']->format('Y-m-d') }}"></div>
                                @continue
                            @endif
                            @php($key = $day['date']->format('Y-m-d'))
                            @php($count = $day['entries']->count())
                            @php($dots = $day['entries']->sortBy(fn ($e) => ($grid['chips'][$e->id]['mine'] ?? false) ? 0 : 1)->values())
                            @php($mine = $dots->contains(fn ($e) => $grid['chips'][$e->id]['mine'] ?? false))
                            @php($holidays = $day['entries']->filter(fn ($e) => $e->type === \App\Enums\CalendarEntryType::Holiday)->pluck('title'))
                            @php($label = $day['date']->format('l j F').', '.($count === 0 ? 'no entries' : $count.' '.($count === 1 ? 'entry' : 'entries')).($mine ? ', you\'re on the rota' : '').($holidays->isNotEmpty() ? ', holiday: '.$holidays->implode(', ') : ''))
                            @php($isSelected = $grid['selected']?->format('Y-m-d') === $key)
                            <button type="button" wire:key="mini-{{ $key }}" wire:click="selectDay('{{ $key }}')"
                                aria-label="{{ $label }}"
                                aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                @class(['portal-cal__mini-day', 'is-past' => $day['isPast'], 'is-today' => $day['isToday'], 'is-selected' => $isSelected])>
                                <span class="portal-cal__mini-number" aria-hidden="true">{{ $day['date']->day }}</span>
                                <span class="portal-cal__dots" aria-hidden="true">
                                    @foreach ($dots->take(3) as $entry)
                                        <span @class([
                                            'portal-cal__dot',
                                            'is-me' => $grid['chips'][$entry->id]['mine'] ?? false,
                                            'is-holiday' => $entry->type === \App\Enums\CalendarEntryType::Holiday,
                                        ])></span>
                                    @endforeach
                                    @if ($count > 3)<span class="portal-cal__more-dots">+{{ $count - 3 }}</span>@endif
                                </span>
                            </button>
                        @endforeach
                    @endforeach
                </div>

                {{-- A short summary is announced when a day is chosen, not every card of the day view. --}}
                @php($selectedCount = $grid['selected'] === null ? 0 : $grid['selectedEntries']->count())
                <p class="sr-only" role="status" aria-live="polite">{{ $grid['selected'] === null ? '' : $grid['selected']->format('l j F').', '.($selectedCount === 0 ? 'nothing on this day' : $selectedCount.' '.($selectedCount === 1 ? 'entry' : 'entries')) }}</p>
                <section class="portal-cal__dayview">
                    @if ($grid['selected'] === null)
                        <p class="portal-cal__empty">Nothing on the calendar this month.</p>
                    @else
                        <h3 class="portal-cal__dayview-title">{{ $grid['selected']->format('l j F') }}</h3>
                        @if ($grid['selectedEntries']->isEmpty())
                            <p class="portal-cal__empty">Nothing on this day.</p>
                        @else
                            <ul class="portal-cal__list">
                                @foreach ($grid['selectedEntries'] as $entry)
                                    @include('livewire.portal.partials.calendar-agenda-card', ['entry' => $entry, 'blocks' => $grid['blocks'][$entry->id] ?? [], 'keyPrefix' => 'day-entry'])
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </section>
            </div>
        </div>
    @endif

    @if ($popup !== null)
        @teleport('body')
        <div class="portal-build__modal portal-cal__modal" role="dialog" aria-modal="true" aria-label="{{ $popup['entry']->title }}" x-data="{
                busy() {
                    return $wire.editingModuleId !== null
                        || ($wire.mountedActions ?? []).length > 0
                        || document.querySelector('.fi-modal-open') !== null;
                },
                dismissUnlessBusy() {
                    if (! this.busy()) $wire.dismissEntry();
                },
            }"
            x-on:keydown.escape.window="dismissUnlessBusy()" x-on:click.self="dismissUnlessBusy()" x-trap.noscroll="true">
            <div class="portal-build__panel portal-cal__panel">
                @include('filament.portal.partials.calendar-entry', ['entry' => $popup['entry'], 'blocks' => $popup['blocks']])
            </div>
        </div>
        @endteleport
    @endif

    @if ($settingsOpen)
        @teleport('body')
        <div class="portal-cal-drawer" role="dialog" aria-modal="true" aria-label="Calendar settings"
            x-data="{ busy() { return document.querySelector('.fi-modal-open') !== null; } }"
            x-on:keydown.escape.window="if (! busy()) $wire.closeSettings()" x-on:click.self="$wire.closeSettings()" x-trap.noscroll="true">
            <div class="portal-cal-drawer__panel">
                <div class="portal-cal-drawer__head">
                    <strong>Calendar settings</strong>
                    <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" label="Close" wire:click="closeSettings" />
                </div>
                @livewire(\App\Livewire\Portal\SectionCalendarSettings::class, ['sectionSlug' => $sectionSlug], key('calendar-settings-'.$sectionSlug))
            </div>
        </div>
        @endteleport
    @endif

    <x-filament-actions::modals />
</div>
