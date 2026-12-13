<x-filament-panels::page>
    @if (filled($this->section()->description))
        <p>{{ $this->section()->description }}</p>
    @endif

    <x-filament::section>
        This application is under construction.
    </x-filament::section>

    @if ($this->canManageMembers())
        <div>
            <x-filament::button tag="a" :href="$this->membersUrl()" icon="heroicon-o-users">
                Members
            </x-filament::button>
        </div>
    @endif
</x-filament-panels::page>
