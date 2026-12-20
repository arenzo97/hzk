<div class="portal-agenda-link" x-data="{
    copied: null,
    editing: false,
    copy(key) {
        const field = this.$refs[key];
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(field.value).then(() => { this.copied = key; setTimeout(() => this.copied = null, 2000) });
        } else {
            field.focus();
            field.select();
        }
    },
}">
    <label for="agenda-link-url">Link</label>
    <div class="portal-agenda-link__url">
        <input id="agenda-link-url" type="text" readonly value="{{ $url }}" x-ref="link" x-on:click="copy('link')" title="Click to copy">
        <x-filament::icon-button icon="heroicon-o-clipboard-document" color="gray" label="Copy link" x-on:click="copy('link')" />
    </div>

    <label for="agenda-link-text">Agenda (Markdown)</label>
    <div class="portal-agenda-link__text">
        <textarea id="agenda-link-text" rows="14" x-ref="text" x-bind:readonly="! editing" x-bind:class="{ 'is-editing': editing }">{{ $text }}</textarea>
        <div class="portal-agenda-link__tools">
            <x-filament::icon-button icon="heroicon-o-pencil" color="gray" label="Edit text" x-bind:aria-pressed="editing" x-on:click="editing = ! editing; if (editing) $nextTick(() => $refs.text.focus())" />
            <x-filament::icon-button icon="heroicon-o-clipboard-document" color="gray" label="Copy text" x-on:click="copy('text')" />
        </div>
    </div>
    <p class="portal-agenda-link__hint" x-show="editing" x-cloak>Your edits are only for copying; they aren't saved.</p>

    <div class="portal-agenda-link__footer">
        <span class="portal-agenda-link__copied" x-show="copied" x-cloak>Copied</span>
        <x-filament::button tag="a" href="{{ $url }}" target="_blank" rel="noopener" size="sm" color="gray" icon="heroicon-o-eye">Preview</x-filament::button>
    </div>
    <span class="sr-only" role="status" aria-live="polite" x-text="copied === 'link' ? 'Link copied' : (copied === 'text' ? 'Text copied' : '')"></span>
</div>
