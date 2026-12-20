<x-portal.public-layout :title="$section->name.' agenda'">
    <h1>{{ $section->name }} agenda</h1>
    <p class="portal-cal__range">{{ $range }}</p>

    <div x-data="{ copied: false }" class="portal-share-actions">
        <textarea x-ref="text" readonly hidden>{{ $text }}</textarea>
        <button type="button" x-on:click="
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText($refs.text.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })
            } else {
                $refs.text.hidden = false; $refs.text.focus(); $refs.text.select()
            }
        ">
            <x-heroicon-o-clipboard-document aria-hidden="true" />
            Copy text
        </button>
        <a href="{{ $portalUrl }}">
            <x-heroicon-o-arrow-right-end-on-rectangle aria-hidden="true" />
            View in portal
        </a>
        <span class="portal-share-actions__copied" x-show="copied" x-cloak>Copied</span>
        <span class="sr-only" role="status" aria-live="polite" x-text="copied ? 'Copied' : ''"></span>
    </div>

    @forelse ($agenda['months'] as $monthKey => $entries)
        <h2 class="portal-cal__month">{{ $entries->first()->date->format('F Y') }}</h2>
        <ul class="portal-cal__list">
            @foreach ($entries as $entry)
                @include('livewire.portal.partials.calendar-agenda-card', ['entry' => $entry, 'blocks' => $agenda['blocks'][$entry->id] ?? [], 'readonly' => true, 'me' => null])
            @endforeach
        </ul>
    @empty
        <p class="portal-cal__empty">Nothing on the calendar for these dates.</p>
    @endforelse

    <x-slot:scripts>@livewireScripts</x-slot:scripts>
</x-portal.public-layout>
