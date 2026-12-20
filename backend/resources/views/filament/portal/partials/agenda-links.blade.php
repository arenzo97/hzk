<div class="portal-public-link" x-data="{ copied: null }">
    @forelse ($shares as $share)
        @php($url = route('filament.portal.public-agenda', ['token' => $share->token]))
        <div class="portal-share-link" wire:key="agenda-link-{{ $share->id }}">
            <span>{{ $share->starts_on->format('d/m/y') }} – {{ $share->ends_on->format('d/m/y') }} · by {{ $share->creator?->name }}</span>
            <button type="button" class="portal-rota-tabs__tab" x-on:click="
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(@js($url)).then(() => { copied = {{ $share->id }}; setTimeout(() => copied = null, 2000) })
                } else { window.prompt('Copy this link', @js($url)) }
            ">
                <span x-show="copied !== {{ $share->id }}">Copy link</span><span x-show="copied === {{ $share->id }}" x-cloak>Copied</span>
            </button>
            @if ($canRevoke($share))
                <button type="button" class="portal-rota-tabs__tab" wire:click="revokeAgendaLink({{ $share->id }})" wire:confirm="Revoke this link? Anyone who has it will lose access.">Revoke</button>
            @endif
        </div>
    @empty
        <p>No shared agenda links yet.</p>
    @endforelse
    <span class="sr-only" role="status" aria-live="polite" x-text="copied ? 'Copied' : ''"></span>
</div>
