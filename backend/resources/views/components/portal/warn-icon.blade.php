@props(['label'])
{{-- A deliberately quiet marker for something that may be missing: never danger-coloured. The text is always written out (not a tooltip), so keyboard and magnifier users see it too. --}}
<span class="portal-review__warn"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="portal-review__warn-icon" aria-hidden="true" /><span class="portal-review__warn-text">{{ $label }}</span></span>
