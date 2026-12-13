<x-filament-panels::page>
    @php($rota = $this->rota())
    @php($tabs = $this->tabs())
    @php($manager = $this->canManageRotas())

    <div>
        <x-filament::link :href="$this->backUrl()" icon="heroicon-o-arrow-left">
            Back to {{ $this->section()->name }} rotas
        </x-filament::link>
    </div>

    @if (count($tabs) > 1)
        <nav class="portal-rota-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" wire:click="selectTab('{{ $key }}')" @class(['portal-rota-tabs__tab', 'is-active' => $tab === $key])>{{ $label }}</button>
            @endforeach
        </nav>
    @endif

    @if ($tab === 'calendar' && $manager)
        <x-filament::section>
            @livewire(\App\Livewire\Portal\RotaMonthGrid::class, ['rotaId' => $rota->getKey(), 'mode' => 'dates'], key('grid-dates-'.$rota->getKey()))
        </x-filament::section>
    @elseif ($tab === 'build' && $manager)
        <x-filament::section>
            @livewire(\App\Livewire\Portal\RotaBuildGrid::class, ['rotaId' => $rota->getKey()], key('build-'.$rota->getKey()))
        </x-filament::section>
    @else
        @if ($manager)
            <x-filament::section heading="Answers">
                @livewire(\App\Livewire\Portal\RotaAvailabilityTable::class, ['rotaId' => $rota->getKey()], key('table-'.$rota->getKey()))
            </x-filament::section>
        @endif

        @if ($this->section()->members()->whereKey(auth()->id())->exists())
            <x-filament::section :heading="$manager ? 'Your availability' : 'Give your availability'">
                @livewire(\App\Livewire\Portal\RotaMonthGrid::class, ['rotaId' => $rota->getKey(), 'mode' => 'availability'], key('grid-availability-'.$rota->getKey()))
            </x-filament::section>
        @elseif (! $manager)
            <x-filament::section>You are viewing this rota without being a member of the section.</x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
