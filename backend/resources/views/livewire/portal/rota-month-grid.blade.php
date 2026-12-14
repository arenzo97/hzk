<div class="portal-month">
    <div class="portal-month__bar">
        <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
        <strong class="portal-month__title">{{ $monthLabel }}</strong>
        <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
    </div>

    @if ($mode === 'dates' && $manager)
        <div class="portal-month__tools">
            {{ $this->newEntryAction }}
            {{ $this->addSeriesAction }}
            {{ $this->newSeriesAction }}
            <x-filament::button color="{{ $rota->availability_open ? 'warning' : 'gray' }}" wire:click="toggleCollecting" icon="heroicon-o-hand-raised">
                {{ $rota->availability_open ? 'Collecting availability (stop)' : 'Collect availability' }}
            </x-filament::button>
        </div>
        <p class="portal-month__hint">These are the team's calendar entries. Click one to add it to the rota or take it off. Past entries cannot be changed.</p>
    @elseif ($mode === 'availability')
        <p class="portal-month__hint">
            @if ($canAnswer)
                Tap a highlighted entry to set your availability. {{ $rota->availability_mode === \App\Enums\AvailabilityMode::UnavailableOnly ? 'Each tap toggles unavailable. Not set means you are available.' : 'Each tap cycles: available, unavailable, no answer.' }}
            @elseif ($rota->availability_open)
                Only members of the section can give availability.
            @else
                Availability is not being collected right now.
            @endif
        </p>
    @endif

    <div class="portal-month__grid" role="grid">
        @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
            <div class="portal-month__dow">{{ $name }}</div>
        @endforeach

        @foreach ($weeks as $week)
            @foreach ($week as $day)
                @php($items = $mode === 'availability' ? array_values(array_filter($day['entries'], fn ($i) => $i['rotaDate'] !== null)) : $day['entries'])
                <div @class([
                    'portal-month__day',
                    'is-out' => ! $day['inMonth'],
                    'is-past' => $day['isPast'],
                    'is-today' => $day['isToday'],
                    'is-rota' => collect($day['entries'])->contains(fn ($i) => $i['rotaDate'] !== null),
                ]) wire:key="day-{{ $day['date']->format('Y-m-d') }}">
                    @php($canAdd = $mode === 'dates' && $manager && ! $day['isPast'])
                    @php($addLabel = 'Add entry on '.$day['date']->format('l j F'))
                    <div class="portal-month__cell portal-month__cell--static">
                        @if ($canAdd)
                            <button type="button" class="portal-month__fill" wire:click="mountAction('newEntry', { date: '{{ $day['date']->format('Y-m-d') }}' })" aria-label="{{ $addLabel }}"></button>
                        @endif
                        <span class="portal-month__number">{{ $day['date']->day }}</span>
                        @if ($canAdd && count($items) > 0)
                            <button type="button" class="portal-month__add" wire:click="mountAction('newEntry', { date: '{{ $day['date']->format('Y-m-d') }}' })" aria-label="{{ $addLabel }}" title="{{ $addLabel }}">+</button>
                        @endif
                        @foreach ($items as $item)
                            @php($entry = $item['entry'])
                            @php($rotaDate = $item['rotaDate'])
                            @php($time = $entry->starts_at ? substr((string) $entry->starts_at, 0, 5) : null)
                            @if ($mode === 'dates')
                                <button type="button" wire:key="entry-{{ $entry->id }}" @if ($manager && ! $day['isPast']) wire:click="toggleEntry({{ $entry->id }})" @endif
                                    @class(['portal-month__chip', 'is-on' => $rotaDate !== null]) @disabled($day['isPast'] || ! $manager)
                                    aria-pressed="{{ $rotaDate !== null ? 'true' : 'false' }}">
                                    @if ($time)<span class="portal-month__time">{{ $time }}</span>@endif
                                    <span class="portal-month__label">{{ $entry->title }}</span>
                                </button>
                            @else
                                @php($answer = $answers[$rotaDate->id] ?? null)
                                @php($answerable = $canAnswer && ! $day['isPast'])
                                @php($lockedReason = $answerable ? null : ($day['isPast'] ? 'Past date' : ($rota->availability_open ? 'Only section members can answer' : 'Collection closed')))
                                <button type="button" wire:key="rd-{{ $rotaDate->id }}" @if ($answerable) wire:click="answer({{ $rotaDate->id }})" @endif
                                    @class(['portal-month__chip', 'is-on', 'is-answerable' => $answerable, 'is-locked' => ! $answerable]) @disabled(! $answerable)
                                    @if ($lockedReason) title="{{ $lockedReason }}" @endif>
                                    @if ($time)<span class="portal-month__time">{{ $time }}</span>@endif
                                    <span class="portal-month__label">{{ $entry->title }}</span>
                                    @if ($answer)
                                        <span @class(['portal-month__badge', 'is-yes' => $answer->value === 'available', 'is-no' => $answer->value === 'unavailable'])>
                                            {{ $answer->value === 'available' ? 'Available' : 'Unavailable' }}
                                        </span>
                                    @endif
                                    @if ($lockedReason)
                                        <span class="portal-month__lock"><x-filament::icon icon="heroicon-m-lock-closed" class="portal-month__lock-icon" /><span class="portal-month__lock-text">{{ $lockedReason }}</span></span>
                                    @endif
                                </button>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endforeach
        @endforeach
    </div>

    <x-filament-actions::modals />
</div>
