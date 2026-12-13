<x-filament-panels::page>
    @if (filled($this->section()->description))
        <p>{{ $this->section()->description }}</p>
    @endif

    @php($tabs = $this->tabs())

    @if ($tabs === [])
        <x-filament::section>
            This application is under construction.
        </x-filament::section>
    @else
        @if (count($tabs) > 1)
            <nav class="portal-rota-tabs" role="tablist">
                @foreach ($tabs as $key => $label)
                    <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="selectTab('{{ $key }}')" @class(['portal-rota-tabs__tab', 'is-active' => $tab === $key])>{{ $label }}</button>
                @endforeach
            </nav>
        @endif

        @if ($tab === 'rotas')
            @php($rotas = $this->visibleRotas())

            @if ($rotas->isNotEmpty())
                <x-filament::section heading="Rotas" class="portal-rota-strip">
                    <ul class="portal-rota-list">
                        @foreach ($rotas->take(5) as $rota)
                            <li>
                                <a href="{{ \App\Filament\Portal\Pages\RotaPage::urlFor($this->section(), $rota) }}">{{ $rota->name }}</a>
                                @include('filament.portal.partials.rota-badge', ['rota' => $rota])
                                @include('filament.portal.partials.rota-summary', ['rota' => $rota])
                            </li>
                        @endforeach
                    </ul>
                    <x-filament::link :href="$this->rotasUrl()">View all rotas</x-filament::link>
                </x-filament::section>
            @else
                <x-filament::section heading="Rotas">
                    <p>No rotas have been created yet.</p>
                    <x-filament::link :href="$this->rotasUrl()">Manage rotas</x-filament::link>
                </x-filament::section>
            @endif
        @elseif ($tab === 'website')
            @php($websitePages = $this->websitePages())

            <div @class(['portal-page-grid', 'portal-page-grid--count-'.$websitePages->count() => $websitePages->count() <= 2])>
                @foreach ($websitePages as $websitePage)
                    @include('filament.portal.partials.page-card', ['page' => $websitePage])
                @endforeach
            </div>
        @endif
    @endif
</x-filament-panels::page>
