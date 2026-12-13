<x-filament-panels::page>
    <div>
        <x-filament::link :href="$this->backUrl()" icon="heroicon-o-arrow-left">
            Back to {{ $this->section()->name }}
        </x-filament::link>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
