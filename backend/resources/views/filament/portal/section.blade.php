<x-filament-panels::page>
    @if (filled($this->section()->description))
        <p>{{ $this->section()->description }}</p>
    @endif

    @php($websitePages = $this->websitePages())

    @if ($websitePages->isNotEmpty())
        <div @class(['portal-page-grid', 'portal-page-grid--count-'.$websitePages->count() => $websitePages->count() <= 2])>
            @foreach ($websitePages as $websitePage)
                @include('filament.portal.partials.page-card', ['page' => $websitePage])
            @endforeach
        </div>
    @else
        <x-filament::section>
            This application is under construction.
        </x-filament::section>
    @endif
</x-filament-panels::page>
