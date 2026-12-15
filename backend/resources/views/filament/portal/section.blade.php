<x-filament-panels::page>
    @if (filled($this->section()->description))
        <p>{{ $this->section()->description }}</p>
    @endif

    @php($tabs = $this->tabs())

    @if (count($tabs) > 1)
        <nav class="portal-rota-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="selectTab('{{ $key }}')" @class(['portal-rota-tabs__tab', 'is-active' => $tab === $key])>{{ $label }}</button>
            @endforeach
        </nav>
    @endif

    @if ($tab === 'calendar')
        @livewire(\App\Livewire\Portal\SectionCalendar::class, ['sectionSlug' => $this->sectionSlug, 'entry' => $this->openEntryId()], key('calendar-'.$this->sectionSlug))
    @elseif ($tab === 'calendar-settings')
        @livewire(\App\Livewire\Portal\SectionCalendarSettings::class, ['sectionSlug' => $this->sectionSlug], key('calendar-settings-'.$this->sectionSlug))
    @elseif ($tab === 'website')
        @php($websitePages = $this->websitePages())

        <div @class(['portal-page-grid', 'portal-page-grid--count-'.$websitePages->count() => $websitePages->count() <= 2])>
            @foreach ($websitePages as $websitePage)
                @include('filament.portal.partials.page-card', ['page' => $websitePage])
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
