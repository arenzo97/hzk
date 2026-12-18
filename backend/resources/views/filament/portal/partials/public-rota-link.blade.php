{{-- The "Share public link" tab of the share modal: the trust-based /r/ link for people without an account. --}}
<div class="portal-public-link">
    <ol class="portal-share-steps">
        <li>Turn on the public link.</li>
        <li>Copy it and post it in your team's group chat.</li>
        <li>They open it, pick their name and give availability, and see the rota once it's published.</li>
    </ol>
    @if ($publicUrl)
        <div x-data="{ copied: false }" class="portal-share-link">
            <input type="text" readonly value="{{ $publicUrl }}" x-ref="url" aria-label="Public link" onfocus="this.select()">
            <button type="button" class="portal-rota-tabs__tab" x-on:click="
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText($refs.url.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })
                } else { $refs.url.focus(); $refs.url.select() }
            ">
                <span x-show="!copied">Copy link</span><span x-show="copied" x-cloak>Copied</span>
            </button>
            <span class="sr-only" role="status" aria-live="polite" x-text="copied ? 'Link copied' : ''"></span>
        </div>
    @endif
</div>
