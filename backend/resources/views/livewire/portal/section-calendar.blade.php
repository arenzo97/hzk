<div class="portal-cal">
    <div class="portal-cal__bar">
        <div class="portal-cal__switch" role="group" aria-label="Calendar view">
            <button type="button" wire:click="$set('view', 'agenda')" aria-pressed="{{ $view === 'agenda' ? 'true' : 'false' }}" @class(['is-active' => $view === 'agenda'])>Agenda</button>
            <button type="button" wire:click="$set('view', 'month')" aria-pressed="{{ $view === 'month' ? 'true' : 'false' }}" @class(['is-active' => $view === 'month'])>Month</button>
        </div>
        @if ($view === 'agenda')
            <label class="portal-cal__past"><input type="checkbox" wire:model.live="showPast"> Show past</label>
        @endif
        <div class="portal-cal__tools">
            @if ($this->newEntryAction->isVisible())
                {{ $this->newEntryAction }}
            @endif
            @if ($this->canManageSettings())
                <x-filament::dropdown placement="bottom-end">
                    <x-slot name="trigger">
                        <x-filament::icon-button icon="heroicon-m-ellipsis-vertical" color="gray" label="More calendar options" />
                    </x-slot>
                    <x-filament::dropdown.list>
                        <x-filament::dropdown.list.item icon="heroicon-o-cog-6-tooth" wire:click="openSettings">Calendar settings</x-filament::dropdown.list.item>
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
                <h3 class="portal-cal__month" wire:key="month-{{ $monthKey }}">{{ mb_strtoupper($entries->first()->date->format('F Y')) }}</h3>
                <ul class="portal-cal__list">
                    @foreach ($entries as $entry)
                        @php($holiday = $entry->type === \App\Enums\CalendarEntryType::Holiday)
                        @php($blocks = $agenda['blocks'][$entry->id] ?? [])
                        <li wire:key="entry-{{ $entry->id }}" @class(['portal-cal__card', 'is-holiday' => $holiday, 'is-compact' => $blocks === []])>
                            <button type="button" class="portal-cal__row" wire:click="openEntry({{ $entry->id }})">
                                <span class="portal-cal__date">{{ $entry->date->format('D j') }}</span>
                                <span class="portal-cal__time">{{ \App\Livewire\Portal\SectionCalendar::timeLabel($entry) }}</span>
                                <span class="portal-cal__title">{{ $entry->title }}@if (filled($entry->venue)) <span class="portal-cal__venue">· {{ $entry->venue }}</span>@endif</span>
                                @if ($holiday)
                                    <span class="portal-cal__holiday">(holiday)</span>
                                @elseif ($blocks === [])
                                    <span class="portal-cal__nothing">(nothing added yet)</span>
                                @endif
                            </button>
                            @if ($blocks !== [])
                                <div class="portal-cal__content"
                                    x-on:click="if (! $event.target.closest('a, button') && ! window.getSelection()?.toString()) $wire.openEntry({{ $entry->id }})">
                                    @foreach (collect($blocks)->partition(fn ($block) => $block['module']->kind === \App\Enums\CalendarModuleKind::Rota) as $column => $group)
                                        @continue($group->isEmpty())
                                        <div @class(['portal-cal__col', 'portal-cal__col--rota' => $column === 0, 'portal-cal__col--info' => $column === 1])>
                                            @foreach ($group as $block)
                                                <div class="portal-cal__inline" wire:key="entry-{{ $entry->id }}-module-{{ $block['module']->id }}">
                                                    @include('portal.calendar.modules.'.$block['module']->kind->value, ['module' => $block['module'], 'inline' => true, 'me' => $me] + $block['data'])
                                                </div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </li>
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
                <strong class="portal-month__title">{{ $monthLabel }}</strong>
                <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
            </div>

            <div class="portal-month__grid" role="grid">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
                    <div class="portal-month__dow">{{ $name }}</div>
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
