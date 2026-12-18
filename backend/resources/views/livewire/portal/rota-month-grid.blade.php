<div class="portal-month">
    @if ($mode === 'availability')
        {{-- Always in the page so screen readers announce the new answer after each tap. --}}
        <p class="sr-only" role="status" aria-live="polite">{{ $announcement }}</p>
        @include('livewire.portal.partials.availability-month', ['cycleAction' => 'answer'])
    @else
        <div class="portal-month__bar">
            <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
            <strong class="portal-month__title" aria-live="polite" aria-atomic="true">{{ $monthLabel }}</strong>
            <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
        </div>

        @if ($manager)
            <div class="portal-month__tools">
                {{ $this->newEntryAction }}
                {{ $this->addSeriesAction }}
                {{ $this->newSeriesAction }}
                <x-filament::button color="{{ $rota->availability_open ? 'warning' : 'gray' }}" wire:click="toggleCollecting" icon="heroicon-o-hand-raised">
                    {{ $rota->availability_open ? 'Collecting availability (stop)' : 'Collect availability' }}
                </x-filament::button>
            </div>
            <p class="portal-month__hint">These are the team's calendar entries. Click one to add it to the rota or take it off. Past entries cannot be changed.</p>
        @endif

        @php($availability = app(\App\Portal\Rotas\RotaAvailability::class))
        {{-- No grid role: each chip's name carries its full date, so the weekday headings are visual only. --}}
        <div class="portal-month__grid portal-month__grid--list">
            @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
                <div class="portal-month__dow" aria-hidden="true">{{ $name }}</div>
            @endforeach

            @foreach ($weeks as $week)
                @foreach ($week as $day)
                    @php($items = $day['entries'])
                    <div @class([
                        'portal-month__day',
                        'is-out' => ! $day['inMonth'],
                        'is-past' => $day['isPast'],
                        'is-today' => $day['isToday'],
                        'is-rota' => collect($items)->contains(fn ($i) => $i['rotaDate'] !== null),
                        'has-items' => $items !== [],
                    ]) wire:key="day-{{ $day['date']->format('Y-m-d') }}">
                        @php($canAdd = $manager && ! $day['isPast'])
                        @php($addLabel = 'Add entry on '.$day['date']->format('l j F'))
                        <div class="portal-month__cell portal-month__cell--static">
                            @if ($canAdd)
                                <button type="button" class="portal-month__fill" wire:click="mountAction('newEntry', { date: '{{ $day['date']->format('Y-m-d') }}' })" aria-label="{{ $addLabel }}"></button>
                            @endif
                            <span class="portal-month__number">{{ $day['date']->day }}</span>
                            @if ($items !== [])<span class="portal-month__wday">{{ $day['date']->format('D') }}</span>@endif
                            @if ($canAdd && count($items) > 0)
                                <button type="button" class="portal-month__add" wire:click="mountAction('newEntry', { date: '{{ $day['date']->format('Y-m-d') }}' })" aria-label="{{ $addLabel }}" title="{{ $addLabel }}">+</button>
                            @endif
                            @foreach ($items as $item)
                                @php($entry = $item['entry'])
                                @php($rotaDate = $item['rotaDate'])
                                @php($time = $entry->starts_at ? substr((string) $entry->starts_at, 0, 5) : null)
                                <button type="button" wire:key="entry-{{ $entry->id }}" @if ($manager && ! $day['isPast']) wire:click="toggleEntry({{ $entry->id }})" @endif
                                    @class(['portal-month__chip', 'is-on' => $rotaDate !== null]) @disabled($day['isPast'] || ! $manager)
                                    aria-label="{{ $availability->entryName($entry) }}" aria-pressed="{{ $rotaDate !== null ? 'true' : 'false' }}">
                                    @if ($time)<span class="portal-month__time">{{ $time }}</span>@endif
                                    <span class="portal-month__label">{{ $entry->title }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            @endforeach
        </div>
        @unless (collect($weeks)->flatten(1)->contains(fn ($d) => $d['inMonth'] && $d['entries'] !== []))
            <p class="portal-month__none">No calendar entries this month.</p>
        @endunless
    @endif

    <x-filament-actions::modals />
</div>
