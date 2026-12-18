@props(['name', 'note' => null, 'highlight' => false, 'avatarUrl' => null, 'compact' => false])
@php
    $url = is_string($avatarUrl) && preg_match('#^https?://#i', $avatarUrl) === 1 ? $avatarUrl : null;
    $title = $compact ? $name.(filled($note) ? ' · '.$note : '').($highlight ? ' (you)' : '') : ($highlight ? 'You' : null);
@endphp
<span @class(['portal-person', 'is-me' => $highlight, 'is-compact' => $compact]) @if ($title) title="{{ $title }}" @endif>
    @if ($url)
        <img class="portal-person__avatar" src="{{ $url }}" alt="" loading="lazy">
    @else
        <span class="portal-person__avatar is-initials" style="--hue: {{ \App\Portal\People\Initials::hue($name) }}" aria-hidden="true">{{ \App\Portal\People\Initials::for($name) }}</span>
    @endif
    <span @class(['portal-person__name', 'sr-only' => $compact])>{{ $name }}</span>@if (filled($note))<span @class(['portal-person__note', 'sr-only' => $compact])> · {{ $note }}</span>@endif
    @if ($highlight)
        {{-- Not colour alone: a visible "You" tag on the full badge; the compact one has its ring. --}}
        @unless ($compact)<span class="portal-person__you" aria-hidden="true">You</span>@endunless<span class="sr-only"> (you)</span>
    @endif
</span>
