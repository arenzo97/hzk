<x-portal.public-layout :title="$rota->name">
    <h1>{{ $rota->name }}</h1>
    @if ($rota->description)<p>{{ $rota->description }}</p>@endif
    @include('filament.portal.partials.rota-table', ['table' => $table, 'me' => null, 'announcement' => $rota->published_announcement])
</x-portal.public-layout>
