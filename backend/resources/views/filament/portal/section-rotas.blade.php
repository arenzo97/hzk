<x-filament-panels::page>
    <div>
        <x-filament::link :href="$this->backUrl()" icon="heroicon-o-arrow-left">
            Back to {{ $this->section()->name }}
        </x-filament::link>
    </div>

    @php($rotas = $this->rotas())

    @if ($rotas->isEmpty())
        <x-filament::section>No rotas yet.</x-filament::section>
    @else
        <x-filament::section>
            <ul class="portal-rota-list">
                @foreach ($rotas as $rota)
                    <li>
                        <a href="{{ \App\Filament\Portal\Pages\RotaPage::urlFor($this->section(), $rota) }}">{{ $rota->name }}</a>
                        @include('filament.portal.partials.rota-badge', ['rota' => $rota])
                        @if (filled($rota->description))
                            <p class="portal-rota-list__description">{{ $rota->description }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
