@props(['name', 'note' => null, 'highlight' => false, 'avatarUrl' => null])
@php
    $url = is_string($avatarUrl) && preg_match('#^https?://#i', $avatarUrl) === 1 ? $avatarUrl : null;
@endphp
<span @class(['portal-person', 'is-me' => $highlight]) @if ($highlight) title="You" @endif>
    @if ($url)
        <img class="portal-person__avatar" src="{{ $url }}" alt="" loading="lazy">
    @else
        <span class="portal-person__avatar is-initials" style="--hue: {{ \App\Portal\People\Initials::hue($name) }}" aria-hidden="true">{{ \App\Portal\People\Initials::for($name) }}</span>
    @endif
    <span class="portal-person__name">{{ $name }}</span>@if (filled($note))<span class="portal-person__note"> · {{ $note }}</span>@endif
    @if ($highlight)<span class="sr-only"> (you)</span>@endif
</span>
