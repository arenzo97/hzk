<x-filament-panels::page>
    @if (filled($this->section()->description))
        <p>{{ $this->section()->description }}</p>
    @endif

    @php($websitePages = $this->websitePages())

    @if ($websitePages->isNotEmpty())
        <x-filament::section heading="Website pages">
            <ul class="portal-page-links">
                @foreach ($websitePages as $websitePage)
                    <li>
                        <a href="{{ $websitePage['url'] }}" target="_blank" rel="noopener noreferrer">{{ $websitePage['title'] }} <span aria-hidden="true">↗</span></a>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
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
