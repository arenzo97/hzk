@props(['label'])
{{-- A deliberately quiet marker for something that may be missing: muted, never danger-coloured. --}}
<span class="portal-review__warn" role="img" aria-label="{{ $label }}" title="{{ $label }}"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="portal-review__warn-icon" /><span class="portal-review__warn-text" aria-hidden="true">{{ $label }}</span></span>
