<x-filament-panels::page>
    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr)); gap: 1.5rem;">
        @foreach ($this->sections() as $section)
            <a href="{{ \App\Filament\Portal\Pages\SectionPage::getUrl(['slug' => $section->slug]) }}">
                <x-filament::section :icon="\App\Portal\PortalNavigation::icon($section)" :heading="$section->name">
                    @if (filled($section->description))
                        {{ $section->description }}
                    @endif
                </x-filament::section>
            </a>
        @endforeach
        <a href="{{ \App\Filament\Portal\Pages\Support::getUrl() }}">
            <x-filament::section icon="heroicon-o-lifebuoy" heading="Support">
                Send feedback or find answers.
            </x-filament::section>
        </a>
    </div>
</x-filament-panels::page>
