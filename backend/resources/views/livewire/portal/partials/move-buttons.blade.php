{{--
    Move up / Move down: the keyboard and single-tap alternative to dragging (WCAG 2.1.1, 2.5.7). Expects $idPrefix,
    $name, $call (the component call without its last argument, e.g. "move(12"), $first and $last. The clicked button
    keeps focus after the re-render, or its partner when it reaches the end of the list.
--}}
<span class="portal-move">
    @foreach ([['up', -1, 'heroicon-m-chevron-up', $first], ['down', 1, 'heroicon-m-chevron-down', $last]] as [$direction, $by, $icon, $atEnd])
        <button type="button" id="{{ $idPrefix }}-{{ $direction }}" class="portal-move__button" aria-label="Move {{ $name }} {{ $direction }}" title="Move {{ $direction }}" @disabled($atEnd)
            x-on:click="$wire.{{ $call }}, {{ $by }}).then(() => { const b = document.getElementById('{{ $idPrefix }}-{{ $direction }}'); (b && ! b.disabled ? b : document.getElementById('{{ $idPrefix }}-{{ $direction === 'up' ? 'down' : 'up' }}'))?.focus() })">
            <x-filament::icon :icon="$icon" class="portal-move__icon" />
        </button>
    @endforeach
</span>
