@props(['suggestions' => [], 'placeholder' => 'Add a tag', 'label' => 'Tags'])

@php($uid = 'tags-'.\Illuminate\Support\Str::slug((string) $attributes->whereStartsWith('wire:model')->first(), '-'))
<div
    {{ $attributes->whereStartsWith('wire:model')->merge(['class' => 'portal-tag-input']) }}
    x-modelable="tags"
    x-data="{
        tags: [],
        draft: '',
        open: false,
        active: -1,
        suggestions: @js(array_values($suggestions)),
        get choices() {
            const q = this.draft.trim().toLowerCase()
            return this.suggestions.filter((s) => ! this.tags.includes(s) && (q === '' || s.includes(q))).slice(0, 8)
        },
        add(value) {
            value = String(value).trim().toLowerCase().slice(0, 30)
            this.draft = ''
            this.active = -1
            if (value === '' || this.tags.includes(value) || this.tags.length >= 20) return
            this.tags = [...this.tags, value]
            this.$dispatch('tags-edited')
        },
        remove(index) {
            this.tags = this.tags.filter((_, i) => i !== index)
            this.$dispatch('tags-edited')
        },
        enter(event) {
            if (this.open && this.active >= 0 && this.choices[this.active] !== undefined) {
                event.preventDefault()
                this.add(this.choices[this.active])
            } else if (this.draft.trim() !== '') {
                event.preventDefault()
                this.add(this.draft)
            }
        },
        move(step) {
            this.open = true
            const n = this.choices.length
            if (n === 0) return
            this.active = this.active < 0 ? (step > 0 ? 0 : n - 1) : (this.active + step + n) % n
        },
    }"
    x-on:click.outside="open = false"
>
    <div class="portal-tag-input__box" x-on:click="$refs.draft.focus()">
        <template x-for="(tag, index) in tags" :key="tag">
            <span class="portal-tag-input__badge">
                <span x-text="tag"></span>
                <button type="button" x-on:click.stop="remove(index)" x-bind:aria-label="'Remove ' + tag">&times;</button>
            </span>
        </template>
        <input
            type="text"
            role="combobox"
            aria-autocomplete="list"
            aria-controls="{{ $uid }}-list"
            x-bind:aria-expanded="(open && choices.length > 0).toString()"
            x-bind:aria-activedescendant="active >= 0 && open ? '{{ $uid }}-opt-' + active : null"
            x-ref="draft"
            x-model="draft"
            maxlength="30"
            autocomplete="off"
            placeholder="{{ $placeholder }}"
            aria-label="{{ $label }}"
            x-on:focus="open = true"
            x-on:input="open = true; active = -1"
            {{-- Leaving the field commits a half-typed tag (intended). --}}
            x-on:blur="add(draft)"
            x-on:keydown.enter="enter($event)"
            x-on:keydown.comma.prevent="add(draft)"
            x-on:keydown.down.prevent="move(1)"
            x-on:keydown.up.prevent="move(-1)"
            x-on:keydown.escape="open = false"
            x-on:keydown.backspace="if (draft === '' && tags.length) remove(tags.length - 1)"
        >
    </div>
    <ul class="portal-tag-input__menu" role="listbox" id="{{ $uid }}-list" x-show="open && choices.length" x-cloak>
        <template x-for="(suggestion, index) in choices" :key="suggestion">
            <li role="option" x-bind:id="'{{ $uid }}-opt-' + index" x-bind:class="{ 'is-active': index === active }" x-bind:aria-selected="index === active" x-text="suggestion" x-on:mousedown.prevent="add(suggestion)"></li>
        </template>
    </ul>
</div>
