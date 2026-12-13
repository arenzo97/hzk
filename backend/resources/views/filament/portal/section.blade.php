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

    @php($rotas = $this->visibleRotas())

    @if ($rotas->isNotEmpty())
        <x-filament::section heading="Rotas" class="portal-rota-strip">
            <ul class="portal-rota-list">
                @foreach ($rotas->take(5) as $rota)
                    <li>
                        <a href="{{ \App\Filament\Portal\Pages\RotaPage::urlFor($this->section(), $rota) }}">{{ $rota->name }}</a>
                        @include('filament.portal.partials.rota-badge', ['rota' => $rota])
                    </li>
                @endforeach
            </ul>
            <x-filament::link :href="$this->rotasUrl()">All rotas</x-filament::link>
        </x-filament::section>
    @endif
</x-filament-panels::page>
