{{--
    The availability month grid, shared by members (RotaMonthGrid, availability mode) and the public rota link.
    Expects: $rota, $weeks, $monthLabel, $answers (rota date id => AvailabilityStatus), $canAnswer, $cycleAction (the
    component method that cycles one rota date's answer). Each tap cycles the answer through RotaAvailability::cycle.
    Each chip's accessible name is "<date>, <time> <title>, <answer>[, <lock reason>]"; the including component keeps a
    persistent polite status region that says the new answer after each tap.
--}}
<div class="portal-month__bar">
    <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
    <strong class="portal-month__title" aria-live="polite" aria-atomic="true">{{ $monthLabel }}</strong>
    <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
</div>

<p class="portal-month__hint">
    @if ($canAnswer)
        Tap a highlighted entry to set your availability. {{ $rota->availability_mode === \App\Enums\AvailabilityMode::UnavailableOnly ? 'Each tap toggles unavailable. Not set means you are available.' : 'Each tap cycles: available, unavailable, no answer.' }}
    @elseif ($rota->availability_open)
        Only members of the section can give availability.
    @else
        Availability is not being collected right now.
    @endif
</p>

@php($availability = app(\App\Portal\Rotas\RotaAvailability::class))
{{-- No grid role: each chip's name carries its full date, so the weekday headings are visual only. --}}
<div class="portal-month__grid portal-month__grid--list">
    @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
        <div class="portal-month__dow" aria-hidden="true">{{ $name }}</div>
    @endforeach

    @foreach ($weeks as $week)
        @foreach ($week as $day)
            @php($items = array_values(array_filter($day['entries'], fn ($i) => $i['rotaDate'] !== null)))
            <div @class([
                'portal-month__day',
                'is-out' => ! $day['inMonth'],
                'is-past' => $day['isPast'],
                'is-today' => $day['isToday'],
                'is-rota' => $items !== [],
                'has-items' => $items !== [],
            ]) wire:key="day-{{ $day['date']->format('Y-m-d') }}">
                <div class="portal-month__cell portal-month__cell--static">
                    <span class="portal-month__number">{{ $day['date']->day }}</span>
                    @if ($items !== [])<span class="portal-month__wday">{{ $day['date']->format('D') }}</span>@endif
                    @foreach ($items as $item)
                        @php($entry = $item['entry'])
                        @php($rotaDate = $item['rotaDate'])
                        @php($time = $entry->starts_at ? substr((string) $entry->starts_at, 0, 5) : null)
                        @php($answer = $answers[$rotaDate->id] ?? null)
                        @php($answerable = $canAnswer && ! $day['isPast'])
                        @php($lockedReason = $answerable ? null : ($day['isPast'] ? 'Past date' : ($rota->availability_open ? 'Only section members can answer' : 'Collection closed')))
                        @php($chipName = $availability->entryName($entry).', '.$availability->answerLabel($rota, $answer).($lockedReason ? ', '.$lockedReason : ''))
                        <button type="button" wire:key="rd-{{ $rotaDate->id }}" @if ($answerable) wire:click="{{ $cycleAction }}({{ $rotaDate->id }})" @endif
                            @class(['portal-month__chip', 'is-on', 'is-answerable' => $answerable, 'is-locked' => ! $answerable]) @disabled(! $answerable)
                            aria-label="{{ $chipName }}" @if ($lockedReason) title="{{ $lockedReason }}" @endif>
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
                    @endforeach
                </div>
            </div>
        @endforeach
    @endforeach
</div>
@unless (collect($weeks)->flatten(1)->contains(fn ($d) => $d['inMonth'] && collect($d['entries'])->contains(fn ($i) => $i['rotaDate'] !== null)))
    <p class="portal-month__none">No rota dates this month.</p>
@endunless
