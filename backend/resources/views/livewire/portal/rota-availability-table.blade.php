<div wire:poll.5s.visible class="portal-answers">
    <div class="portal-answers__bar">
        <div class="portal-cal__switch" role="group" aria-label="Show answers">
            <button type="button" wire:click="setView('date')" @class(['is-active' => $view === 'date']) aria-pressed="{{ $view === 'date' ? 'true' : 'false' }}">By date</button>
            <button type="button" wire:click="setView('person')" @class(['is-active' => $view === 'person']) aria-pressed="{{ $view === 'person' ? 'true' : 'false' }}">By person</button>
        </div>
        @if ($view === 'date')
            <label class="portal-cal__past"><input type="checkbox" wire:model.live="showPast"> Show past dates</label>
        @endif
    </div>

    @if ($dates->isEmpty())
        <p>No dates yet. Add some on the Calendar tab.</p>
    @elseif ($memberCount === 0)
        <p>This section has no members.</p>
    @elseif ($view === 'date')
        @if ($shown->isEmpty())
            <p>No upcoming dates.</p>
        @else
            <ul class="portal-answers__dates">
                @foreach ($shown as $date)
                    @php($c = $counts[$date->id])
                    @php($isOpen = isset($names[$date->id]))
                    <li class="portal-answers__row" id="answers-date-{{ $date->id }}" wire:key="answers-date-{{ $date->id }}">
                        <div class="portal-answers__head">
                            <h4 class="portal-answers__when">{{ $date->date->format('D j M Y') }}@if ($date->entry?->starts_at) {{ substr((string) $date->entry->starts_at, 0, 5) }}@endif <span class="portal-answers__title">{{ $date->label }}</span></h4>
                            @if ($unavailableOnly)
<p class="portal-answers__counts"><span class="portal-answers__count is-no"><span aria-hidden="true">✗ </span>{{ $c['unavailable'] }} unavailable</span> · <span class="portal-answers__count">{{ $c['none'] + $c['available'] }} assumed available</span></p>
                            @else
<p class="portal-answers__counts"><span class="portal-answers__count is-yes"><span aria-hidden="true">✓ </span>{{ $c['available'] }} available</span> · <span class="portal-answers__count is-no"><span aria-hidden="true">✗ </span>{{ $c['unavailable'] }} unavailable</span> · <span class="portal-answers__count"><span aria-hidden="true">– </span>{{ $c['none'] }} no answer</span></p>
                            @endif
                            <button type="button" class="portal-answers__toggle" wire:click="toggleDate({{ $date->id }})" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" aria-controls="answers-names-{{ $date->id }}">{{ $isOpen ? 'Hide names' : 'Show names' }}<span class="sr-only">, {{ $date->date->format('l j F') }} {{ $date->label }}</span></button>
                        </div>
                        <div id="answers-names-{{ $date->id }}" class="portal-answers__names" @unless ($isOpen) hidden @endunless>
                            @if ($isOpen)
                                @php($groups = $unavailableOnly
                                    ? ['Unavailable' => $names[$date->id]['unavailable'], 'Assumed available' => [...$names[$date->id]['none'], ...$names[$date->id]['available']]]
                                    : ['Available' => $names[$date->id]['available'], 'Unavailable' => $names[$date->id]['unavailable'], 'No answer' => $names[$date->id]['none']])
                                @foreach ($groups as $heading => $people)
                                    @php(sort($people))
                                    <div class="portal-answers__group">
                                        <h5 class="portal-answers__group-title">{{ $heading }} ({{ count($people) }})</h5>
                                        <ul class="portal-answers__people">
                                            @forelse ($people as $name)
                                                <li><x-portal.person-badge :name="$name" /></li>
                                            @empty
                                                <li class="portal-answers__nobody">No one</li>
                                            @endforelse
                                        </ul>
                                    </div>
                                @endforeach
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @else
        <div class="portal-answers__filters">
            <div class="portal-answers__filter">
                <label for="answers-search">Search names</label>
                <x-filament::input.wrapper>
                    <x-filament::input type="search" id="answers-search" wire:model.live.debounce.300ms="search" placeholder="Name" />
                </x-filament::input.wrapper>
            </div>
            <div class="portal-answers__filter">
                <label for="answers-tag">Tag</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="answers-tag" wire:model.live="tag">
                        <option value="">All members</option>
                        @foreach ($tags as $t)
                            <option value="{{ $t }}">{{ $t }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
            @if (count($months) > 1)
                <div class="portal-answers__filter">
                    <label for="answers-month">Month</label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select id="answers-month" wire:model.live="month">
                            @foreach ($months as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>
            @endif
        </div>
        <p class="sr-only" role="status" aria-live="polite">{{ $people->count() }} {{ $people->count() === 1 ? 'person' : 'people' }} shown</p>

        @if ($people->isEmpty())
            <p>No one matches.</p>
        @else
            <div class="portal-answers__scroll" tabindex="0" role="region" aria-label="Availability answers table">
                <table class="portal-answers__table">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            @foreach ($monthDates as $date)
                                <th scope="col" wire:key="answers-col-{{ $date->id }}">{{ $date->date->format('D j M') }} <small>{{ $date->label }}</small></th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($people as $person)
                            <tr wire:key="answers-person-{{ $person->id }}">
                                <th scope="row">{{ $person->name }}</th>
                                @foreach ($monthDates as $date)
                                    @php($status = $answers->get($date->id.'-'.$person->id))
                                    <td @class(['is-yes' => $status === \App\Enums\AvailabilityStatus::Available, 'is-no' => $status === \App\Enums\AvailabilityStatus::Unavailable])><span aria-hidden="true">{{ match ($status) { \App\Enums\AvailabilityStatus::Available => '✓', \App\Enums\AvailabilityStatus::Unavailable => '✗', default => '–' } }}</span><span class="sr-only">{{ $cellName($person, $date, $status) }}</span></td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
