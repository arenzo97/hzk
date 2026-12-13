<x-filament-panels::page>
    @if (filled($this->section()->description))
        <p>{{ $this->section()->description }}</p>
    @endif

    @php($websitePages = $this->websitePages())

    @if ($websitePages->isNotEmpty())
        <div class="portal-page-grid">
            @foreach ($websitePages as $websitePage)
                @include('filament.portal.partials.page-card', ['page' => $websitePage])
            @endforeach
        </div>
    @else
        <x-filament::section>
            This application is under construction.
        </x-filament::section>
    @endif

    @if ($this->canManageMembers())
        <div>
            <x-filament::button tag="a" :href="$this->membersUrl()" icon="heroicon-o-users">
                Members
            </x-filament::button>
        </div>
    @endif
</x-filament-panels::page>
