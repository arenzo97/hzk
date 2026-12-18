<x-filament-panels::page>
    @php($found = $this->upcoming())
    @if ($found !== null)
        @php([$upcoming, $hasMore] = $found)
        <x-filament::section icon="heroicon-o-calendar-days" heading="Coming up" class="portal-upcoming">
            <x-slot name="afterHeader">
                <div class="portal-upcoming__range" role="group" aria-label="Coming up range">
                    @foreach (\App\Filament\Portal\Pages\Home::RANGES as $key => $label)
                        <button type="button" wire:click="$set('range', '{{ $key }}')" aria-pressed="{{ $range === $key ? 'true' : 'false' }}" @class(['is-on' => $range === $key])>{{ $label }}</button>
                    @endforeach
                </div>
            </x-slot>
            <p class="sr-only" role="status" aria-live="polite">{{ $this->rangeSummary(count($upcoming)) }}</p>
            @if ($upcoming === [])
                <p class="portal-upcoming__empty">{{ $this->rangeEmptyText() }}</p>
            @else
                <ul class="portal-upcoming__list">
                    @foreach ($upcoming as $item)
                        @php($entry = $item['entry'])
                        @php($time = \App\Livewire\Portal\SectionCalendar::timeLabel($entry))
                        @if ($entry->type === \App\Enums\CalendarEntryType::Holiday)
                            <li class="portal-upcoming__holiday">
                                <span class="portal-upcoming__date">{{ $entry->date->format('D j M') }}</span>
                                <span>{{ $entry->title }} <span class="portal-upcoming__muted">(holiday)</span></span>
                            </li>
                        @else
                            @php($links = collect($item['sections'])->map(fn ($s) => ['name' => $s->name, 'url' => \App\Filament\Portal\Pages\SectionPage::getUrl(['slug' => $s->slug, 'tab' => 'calendar', 'entry' => $entry->id])]))
                            <li class="portal-upcoming__item">
                                <a class="portal-upcoming__main" href="{{ $links->first()['url'] }}">
                                    <span class="portal-upcoming__date">{{ $entry->date->format('D j M') }}</span>
                                    <span class="portal-upcoming__body">
                                        <span class="portal-upcoming__title">
                                            @if ($time !== '')<span class="portal-upcoming__time">{{ $time }}</span>@endif
                                            {{ $entry->title }}
                                            @if (filled($entry->venue))<span class="portal-upcoming__muted">· {{ $entry->venue }}</span>@endif
                                        </span>
                                        @if ($item['you'] !== [])
                                            <span class="portal-month__you is-me">You: {{ implode(', ', $item['you']) }}</span>
                                        @endif
                                    </span>
                                </a>
                                <span class="portal-upcoming__sections">
                                    @foreach ($links as $link)
                                        <a href="{{ $link['url'] }}">{{ $link['name'] }}</a>
                                    @endforeach
                                </span>
                            </li>
                        @endif
                    @endforeach
                </ul>
                @if ($hasMore)
                    <button type="button" class="portal-upcoming__more" wire:click="showMore">Show more</button>
                @endif
            @endif
        </x-filament::section>
    @endif

    <div class="portal-home-grid">
        @foreach ($this->sections() as $section)
            <a class="portal-home-card" href="{{ \App\Filament\Portal\Pages\SectionPage::getUrl(['slug' => $section->slug]) }}">
                <x-filament::section :icon="\App\Portal\PortalNavigation::icon($section)" :heading="$section->name">
                    @if (filled($section->description))
                        {{ $section->description }}
                    @endif
                </x-filament::section>
            </a>
        @endforeach
        <a class="portal-home-card" href="{{ \App\Filament\Portal\Pages\Support::getUrl() }}">
            <x-filament::section icon="heroicon-o-lifebuoy" heading="Support">
                Send feedback or find answers.
            </x-filament::section>
        </a>
    </div>
</x-filament-panels::page>
