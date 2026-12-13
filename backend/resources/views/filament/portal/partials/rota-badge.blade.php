@if ($rota->availability_open)
    <x-filament::badge color="warning" tag="span">Give your availability</x-filament::badge>
@endif
@unless ($rota->isPublished())
    <x-filament::badge color="gray" tag="span">Draft</x-filament::badge>
@endunless
