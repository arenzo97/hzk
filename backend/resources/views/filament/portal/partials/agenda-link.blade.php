<div class="portal-public-link" x-data="{ copied: null }">
    @foreach (['link' => [$url, 'Copy link', 'Agenda link'], 'text' => [$text, 'Copy as text', 'Agenda as text']] as $key => [$value, $label, $aria])
        <div class="portal-share-link">
            @if ($key === 'link')
                <input type="text" readonly value="{{ $value }}" x-ref="{{ $key }}" aria-label="{{ $aria }}" onfocus="this.select()">
            @else
                <textarea readonly rows="8" x-ref="{{ $key }}" aria-label="{{ $aria }}" onfocus="this.select()">{{ $value }}</textarea>
            @endif
            <button type="button" class="portal-rota-tabs__tab" x-on:click="
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText($refs.{{ $key }}.value).then(() => { copied = '{{ $key }}'; setTimeout(() => copied = null, 2000) })
                } else { $refs.{{ $key }}.focus(); $refs.{{ $key }}.select() }
            ">
                <span x-show="copied !== '{{ $key }}'">{{ $label }}</span><span x-show="copied === '{{ $key }}'" x-cloak>Copied</span>
            </button>
        </div>
    @endforeach
    <a href="{{ $url }}" target="_blank" rel="noopener" class="portal-rota-tabs__tab">Open</a>
    <span class="sr-only" role="status" aria-live="polite" x-text="copied ? 'Copied' : ''"></span>
</div>
