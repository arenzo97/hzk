{{--
    The published rota as members see it, shared with the public rota link: announcement, the viewer's upcoming
    dates and the full table (names only). Expects: $rota, $table (PublishedRotaTable), $me (person id or null).
--}}
@php($mine = $me === null ? collect() : $table->mine($me))
@if ($rota->published_announcement)
    <x-filament::section heading="Announcement">
        <div class="portal-rota-announcement">{!! nl2br(e($rota->published_announcement)) !!}</div>
    </x-filament::section>
@endif
<x-filament::section heading="Your dates">
    @if ($mine->isEmpty())
        <p>You are not on the rota for any upcoming date.</p>
    @else
        <ul class="portal-rota-mine">
            @foreach ($mine as $row)
                <li>
                    <strong>{{ $row['date']->format('D j M Y') }}</strong>
                    @if ($row['label']) - {{ $row['label'] }}@endif
                    @php($roles = collect($row['cells'])->filter(fn ($people) => collect($people)->contains('person_id', $me))->keys()->filter()->implode(', '))
                    @if ($roles) ({{ $roles }})@endif
                </li>
            @endforeach
        </ul>
    @endif
</x-filament::section>
<x-filament::section heading="Full rota">
    @include('filament.portal.partials.rota-table', ['table' => $table, 'me' => $me])
</x-filament::section>
