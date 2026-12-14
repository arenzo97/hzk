<div class="portal-public">
    <h1>{{ $rota->name }}</h1>
    @if ($rota->description)<p>{{ $rota->description }}</p>@endif

    @if ($notice)
        <p class="portal-public__hint" role="status">{{ $notice }}</p>
    @endif

    @if ($person === null)
        <h2>Who are you?</h2>
        @if ($people->isEmpty())
            <p class="portal-public__hint">There is nobody to choose here.</p>
        @else
            <ul class="portal-public__people">
                @foreach ($people as $candidate)
                    <li wire:key="person-{{ $candidate->id }}">
                        <button type="button" wire:click="pick({{ $candidate->id }})">{{ $candidate->name }}</button>
                    </li>
                @endforeach
            </ul>
        @endif
        <p class="portal-public__hint"><a href="{{ $signInUrl }}">Have an account? Sign in</a></p>
    @else
        <div class="portal-public__bar">
            <h2>{{ $person->name }}</h2>
            <button type="button" class="portal-public__back" wire:click="back">Not you? Choose again</button>
        </div>

        <h3>Availability</h3>
        @if (! $rota->availability_open)
            <p class="portal-public__hint">Availability is not being collected right now.</p>
        @else
            <p class="portal-public__hint">Choose for each date. Each answer is saved straight away.</p>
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
                    @foreach ($weeks as $week)
                        @foreach ($week as $day)
                            @php($items = array_values(array_filter($day['entries'], fn ($i) => $i['rotaDate'] !== null)))
                            <div @class([
                                'portal-month__day',
                                'is-out' => ! $day['inMonth'],
                                'is-past' => $day['isPast'],
                                'is-today' => $day['isToday'],
                                'is-rota' => $items !== [],
                            ]) wire:key="day-{{ $day['date']->format('Y-m-d') }}">
                                <div class="portal-month__cell portal-month__cell--static">
                                    <span class="portal-month__number">{{ $day['date']->day }}</span>
                                    @foreach ($items as $item)
                                        @php($entry = $item['entry'])
                                        @php($rotaDate = $item['rotaDate'])
                                        @php($time = $entry->starts_at ? substr((string) $entry->starts_at, 0, 5) : null)
                                        @php($answer = ($answers[$rotaDate->id] ?? null)?->value)
                                        <div class="portal-month__chip is-on" wire:key="rd-{{ $rotaDate->id }}">
                                            @if ($time)<span class="portal-month__time">{{ $time }}</span>@endif
                                            <span class="portal-month__label">{{ $entry->title }}</span>
                                            @if ($day['isPast'])
                                                @if ($answer)
                                                    <span @class(['portal-month__badge', 'is-yes' => $answer === 'available', 'is-no' => $answer === 'unavailable'])>{{ $answer === 'available' ? 'Available' : 'Unavailable' }}</span>
                                                @endif
                                            @else
                                                <span class="portal-public__choices">
                                                    @unless ($rota->availability_mode === \App\Enums\AvailabilityMode::UnavailableOnly)
                                                    <button type="button" @class(['is-yes', 'is-on' => $answer === 'available']) aria-pressed="{{ $answer === 'available' ? 'true' : 'false' }}" wire:click="setAvailability({{ $rotaDate->id }}, 'available')">Available</button>
                                                    @endunless
                                                    <button type="button" @class(['is-no', 'is-on' => $answer === 'unavailable']) aria-pressed="{{ $answer === 'unavailable' ? 'true' : 'false' }}" wire:click="setAvailability({{ $rotaDate->id }}, 'unavailable')">Unavailable</button>
                                                    <button type="button" @class(['is-none', 'is-on' => $answer === null]) aria-pressed="{{ $answer === null ? 'true' : 'false' }}" wire:click="setAvailability({{ $rotaDate->id }}, null)">Not set</button>
                                                </span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    @endforeach
                </div>
            </div>
        @endif

        <h3>Rota</h3>
        @if ($table === null)
            <p class="portal-rota-empty">Nothing has been published yet.</p>
        @else
            @include('filament.portal.partials.rota-table', ['table' => $table, 'me' => $person->id, 'announcement' => $rota->published_announcement])
        @endif
    @endif
</div>
