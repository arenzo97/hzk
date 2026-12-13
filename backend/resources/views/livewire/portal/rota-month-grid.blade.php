<div class="portal-month">
    <div class="portal-month__bar">
        <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
        <strong class="portal-month__title">{{ $monthLabel }}</strong>
        <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
    </div>

    @if ($mode === 'dates' && $manager)
        <div class="portal-month__tools">
            {{ $this->repeatAction }}
            <x-filament::button color="{{ $rota->availability_open ? 'warning' : 'gray' }}" wire:click="toggleCollecting" icon="heroicon-o-hand-raised">
                {{ $rota->availability_open ? 'Collecting availability (stop)' : 'Collect availability' }}
            </x-filament::button>
        </div>
        <p class="portal-month__hint">Click a day to add or remove it. Past days cannot be changed.</p>
    @elseif ($mode === 'availability')
        <p class="portal-month__hint">
            @if ($canAnswer)
                Tap a highlighted date to set your availability. Each tap cycles: available, unavailable, no answer.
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
                @php($rotaDate = $day['rotaDate'])
                @php($answer = $rotaDate ? ($answers[$rotaDate->id] ?? null) : null)
                @php($answerable = $mode === 'availability' && $rotaDate !== null && $canAnswer && ! $day['isPast'])
                @php($lockedReason = $mode === 'availability' && $rotaDate !== null && ! $answerable ? ($day['isPast'] ? 'Past date' : ($rota->availability_open ? 'Only section members can answer' : 'Collection closed')) : null)
                <div @class([
                    'portal-month__day',
                    'is-out' => ! $day['inMonth'],
                    'is-past' => $day['isPast'],
                    'is-today' => $day['isToday'],
                    'is-rota' => $rotaDate !== null,
                    'is-answerable' => $answerable,
                    'is-locked' => $lockedReason !== null,
                    'is-inert' => $mode === 'availability' && ! $answerable,
                ]) @if ($lockedReason) title="{{ $lockedReason }}" @endif>
                    @if ($mode === 'availability' && ! $answerable)
                        <div class="portal-month__cell portal-month__cell--static">
                            <span class="portal-month__number">{{ $day['date']->day }}</span>
                            @if ($rotaDate && filled($rotaDate->label))
                                <span class="portal-month__label">{{ $rotaDate->label }}</span>
                            @endif
                            @if ($lockedReason)
                                @if ($answer)
                                    <span @class(['portal-month__badge', 'is-yes' => $answer->value === 'available', 'is-no' => $answer->value === 'unavailable'])>
                                        {{ $answer->value === 'available' ? 'Available' : 'Unavailable' }}
                                    </span>
                                @endif
                                <span class="portal-month__lock"><x-filament::icon icon="heroicon-m-lock-closed" class="portal-month__lock-icon" /><span class="portal-month__lock-text">{{ $lockedReason }}</span></span>
                            @endif
                        </div>
                    @else
                        <button type="button" class="portal-month__cell" wire:click="clickDay('{{ $day['date']->format('Y-m-d') }}')" @disabled($day['isPast'])>
                            <span class="portal-month__number">{{ $day['date']->day }}</span>
                            @if ($rotaDate && filled($rotaDate->label))
                                <span class="portal-month__label">{{ $rotaDate->label }}</span>
                            @endif
                            @if ($mode === 'availability' && $answer)
                                <span @class(['portal-month__badge', 'is-yes' => $answer->value === 'available', 'is-no' => $answer->value === 'unavailable'])>
                                    {{ $answer->value === 'available' ? 'Available' : 'Unavailable' }}
                                </span>
                            @endif
                        </button>
                    @endif
                    @if ($mode === 'dates' && $manager && $rotaDate && ! $day['isPast'])
                        <button type="button" class="portal-month__edit" wire:click="mountAction('editDate', { dateId: {{ $rotaDate->id }} })" aria-label="Edit date">&#9998;</button>
                    @endif
                </div>
            @endforeach
        @endforeach
    </div>

    <x-filament-actions::modals />
</div>
