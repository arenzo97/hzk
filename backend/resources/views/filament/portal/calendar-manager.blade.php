<x-filament-panels::page>
    <div class="flex justify-end">
        {{ $this->newEntryAction }}
    </div>

    {{ $this->table }}

    <x-filament-actions::modals />
</x-filament-panels::page>
