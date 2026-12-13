<x-filament-panels::page>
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
