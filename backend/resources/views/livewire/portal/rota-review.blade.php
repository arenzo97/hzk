<div class="portal-review" x-data x-init="if (window.matchMedia('(max-width: 640px)').matches && $wire.view === 'calendar') $wire.setView('agenda')">
    <div class="portal-rota-tabs" role="tablist" aria-label="Review views">
        @foreach (['calendar' => 'Calendar', 'agenda' => 'Agenda'] as $key => $label)
            <button type="button" role="tab" id="review-tab-{{ $key }}" aria-controls="review-panel-{{ $key }}"
                aria-selected="{{ $view === $key ? 'true' : 'false' }}"
                wire:click="setView('{{ $key }}')" @class(['portal-rota-tabs__tab', 'portal-rota-tabs__tab--'.$key, 'is-active' => $view === $key])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($view === 'calendar')
        <div role="tabpanel" id="review-panel-calendar" aria-labelledby="review-tab-calendar" class="portal-month portal-review__panel">
            <div class="portal-month__bar">
                <button type="button" class="portal-month__nav" wire:click="previousMonth" aria-label="Previous month">&lsaquo;</button>
                <strong class="portal-month__title" aria-live="polite" aria-atomic="true">{{ $monthLabel }}</strong>
                <button type="button" class="portal-month__nav" wire:click="nextMonth" aria-label="Next month">&rsaquo;</button>
            </div>
            <div class="portal-month__grid">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)
                    <div class="portal-month__dow">{{ $name }}</div>
                @endforeach
                @foreach ($weeks as $week)
                    @foreach ($week as $day)
                        <div @class([
                            'portal-month__day',
                            'is-out' => ! $day['inMonth'],
                            'is-past' => $day['isPast'],
                            'is-today' => $day['isToday'],
                            'is-rota' => $day['items'] !== [],
                        ]) wire:key="review-day-{{ $day['date']->format('Y-m-d') }}">
                            <div class="portal-month__cell portal-month__cell--static">
                                <span class="portal-review__daytop">
                                    <span class="portal-month__number">{{ $day['date']->day }}</span>
                                    @php($dayWarning = $day['isPast'] ? '' : collect($day['items'])->pluck('warning')->filter()->implode('; '))
                                    @if ($dayWarning !== '')
                                        <x-portal.warn-icon :label="$dayWarning" />
                                    @endif
                                </span>
                                @foreach ($day['items'] as $item)
                                    <div class="portal-review__item" wire:key="review-item-{{ $item['id'] }}">
                                        <span class="portal-review__title">@if ($item['time'])<span class="portal-month__time">{{ $item['time'] }}</span> @endif{{ $item['title'] }}</span>
                                        @foreach ($item['groups'] as $group)
                                            @if ($group['people'] !== [] || $group['role'] !== null)
                                                <div class="portal-review__group">
                                                    @if ($group['role'])<span class="portal-review__role">{{ $group['role'] }}</span>@endif
                                                    @foreach ($group['people'] as $p)
                                                        <x-portal.person-badge :name="$p['name']" :note="$p['note']" :highlight="$me !== null && $p['person_id'] === $me" compact />
                                                    @endforeach
                                                    @if ($group['people'] === [])<span class="portal-review__none">-</span>@endif
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                @endforeach
            </div>
        </div>
    @else
        <div role="tabpanel" id="review-panel-agenda" aria-labelledby="review-tab-agenda" class="portal-review__panel">
            <label class="portal-review__past">
                <input type="checkbox" wire:model.live="showPast"> Show past dates
            </label>
            @foreach (['upcoming' => $upcoming, 'past' => $showPast ? $past : []] as $kind => $list)
                @if ($kind === 'past' && $list !== [])
                    <h3 class="portal-review__subhead">Past</h3>
                @endif
                @if ($kind === 'upcoming' && $list === [])
                    <p class="portal-review__empty">No upcoming dates.</p>
                @endif
                @foreach (collect($list)->groupBy(fn ($item) => $item['date']->format('Y-m')) as $monthKey => $monthItems)
                    <h3 class="portal-cal__month portal-review__month" wire:key="review-month-{{ $kind }}-{{ $monthKey }}">{{ $monthItems->first()['date']->format('F Y') }}</h3>
                    <ul class="portal-review__agenda">
                        @foreach ($monthItems as $item)
                            <li wire:key="agenda-{{ $item['id'] }}" @class(['portal-review__date', 'is-past' => $item['isPast']])>
                                <div class="portal-review__when">
                                    <strong>{{ $item['date']->format('D j M Y') }}</strong>
                                    @if ($item['time'])<span class="portal-month__time">{{ $item['time'] }}</span>@endif
                                    <span>{{ $item['title'] }}</span>
                                    @if (! $item['isPast'] && $item['total'] === 0 && $item['warning'])
                                        <x-portal.warn-icon :label="$item['warning']" />
                                    @endif
                                </div>
                                <ul class="portal-review__roles">
                                    @foreach ($item['groups'] as $group)
                                        <li class="portal-rota-line">
                                            <span class="portal-review__role">{{ $group['role'] ?? 'People' }}</span>
                                            <span class="portal-rota-line__people">
                                                @foreach ($group['people'] as $p)
                                                    <x-portal.person-badge :name="$p['name']" :note="$p['note']" :highlight="$me !== null && $p['person_id'] === $me" />
                                                @endforeach
                                                @if ($group['people'] === [])
                                                    <span class="portal-review__none">-</span>
                                                    @if (! $item['isPast'] && $group['role'] !== null && in_array($group['role'], $item['missing'], true))
                                                        <x-portal.warn-icon :label="'No one on '.$group['role']" />
                                                    @endif
                                                @endif
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            </li>
                        @endforeach
                    </ul>
                @endforeach
            @endforeach
        </div>
    @endif

    <div class="portal-review__charts">
        @php($maxPerson = max(1, ...array_map(fn ($r) => $r['count'], $stats['perMember'] ?: [['count' => 0]])))
        <figure class="portal-chart" data-chart="per-person">
            <figcaption class="portal-chart__title">Assignments per person</figcaption>
            <div class="portal-chart__bars" aria-hidden="true">
                @foreach ($stats['perMember'] as $row)
                    <div @class(['portal-chart__row', 'is-zero' => $row['count'] === 0])>
                        <span class="portal-chart__label" title="{{ $row['person']->name }}">{{ $row['person']->name }}</span>
                        <span class="portal-chart__track"><span class="portal-chart__fill" style="width: {{ round($row['count'] / $maxPerson * 100, 1) }}%"></span></span>
                        <span class="portal-chart__value">{{ $row['count'] }}</span>
                    </div>
                @endforeach
            </div>
            <table class="sr-only">
                <caption>Assignments per person on upcoming dates</caption>
                <thead><tr><th scope="col">Person</th><th scope="col">Assignments</th></tr></thead>
                <tbody>
                    @foreach ($stats['perMember'] as $row)
                        <tr>
                            <th scope="row">{{ $row['person']->name }}</th>
                            <td>{{ $row['count'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </figure>

        @php($maxPeople = max(1, ...array_map(fn ($i) => $i['people'], $upcoming ?: [['people' => 0]])))
        <figure class="portal-chart" data-chart="per-date">
            <figcaption class="portal-chart__title">{{ $hasRoles ? 'Roles filled per date' : 'People per date' }}</figcaption>
            @if ($upcoming === [])
                <p class="portal-review__empty">No upcoming dates.</p>
            @else
                <div class="portal-chart__bars" aria-hidden="true">
                    @foreach ($upcoming as $item)
                        @php($value = $hasRoles ? $item['filled'] : $item['people'])
                        @php($max = $hasRoles ? max(1, $item['total']) : $maxPeople)
                        <div @class(['portal-chart__row', 'is-zero' => $value === 0])>
                            <span class="portal-chart__label">{{ $item['date']->format('D j M') }}@if ($item['title']) · {{ $item['title'] }}@endif</span>
                            <span class="portal-chart__track"><span class="portal-chart__fill" style="width: {{ round($value / $max * 100, 1) }}%"></span></span>
                            <span class="portal-chart__value">{{ $hasRoles ? $item['filled'].'/'.$item['total'] : $value }}@if ($item['warning']) <x-filament::icon icon="heroicon-o-exclamation-triangle" class="portal-review__warn-icon portal-review__warn" />@endif</span>
                        </div>
                    @endforeach
                </div>
                <table class="sr-only">
                    <caption>{{ $hasRoles ? 'Roles filled per upcoming date' : 'People per upcoming date' }}</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">{{ $hasRoles ? 'Roles filled' : 'People' }}</th><th scope="col">Missing</th></tr></thead>
                    <tbody>
                        @foreach ($upcoming as $item)
                            <tr>
                                <th scope="row">{{ $item['date']->format('D j M Y') }}@if ($item['title']) - {{ $item['title'] }}@endif</th>
                                <td>{{ $hasRoles ? $item['filled'].' of '.$item['total'] : $item['people'] }}</td>
                                <td>{{ $item['missing'] === [] ? 'None' : implode(', ', $item['missing']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </figure>

        <div class="portal-review__notes">
            @if ($stats['mode'] === \App\Enums\AvailabilityMode::UnavailableOnly)
                @php($unavailable = collect($stats['perMember'])->filter(fn ($r) => ($stats['unavailableByPerson'][$r['person']->id] ?? 0) > 0))
                <p>Availability (not set counts as available):
                    @if ($unavailable->isEmpty())
                        nobody has marked a date unavailable.
                    @else
                        {{ $unavailable->map(fn ($r) => $r['person']->name.' '.$stats['unavailableByPerson'][$r['person']->id])->implode(', ') }} unavailable.
                    @endif
                </p>
            @else
                <p>Availability: {{ $stats['availability']['answered'] }} answered, {{ $stats['availability']['notAnswered'] }} not answered.</p>
            @endif
            @if ($stats['unavailableAssigned'] !== [])
                <p>Assigned but unavailable: {{ collect($stats['unavailableAssigned'])->map(fn ($r) => $r['person']->name.' ('.$r['date']->format('j M').($r['role'] ? ', '.$r['role'] : '').')')->implode('; ') }}.</p>
            @endif
            @php($doubles = collect($stats['perMember'])->filter(fn ($r) => $r['doubleRoleDates'] !== []))
            @if ($doubles->isNotEmpty())
                <p>More than one role on a date: {{ $doubles->map(fn ($r) => $r['person']->name.' ('.collect($r['doubleRoleDates'])->map(fn ($d) => $d->format('j M'))->implode(', ').')')->implode('; ') }}.</p>
            @endif
        </div>
    </div>
</div>
