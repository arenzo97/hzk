<x-portal.public-layout :title="$section->name.' agenda'">
    <h1>{{ $section->name }} agenda</h1>
    <p class="portal-cal__range">{{ $range }}</p>

    <div x-data="{ copied: false }" class="portal-share-link">
        <textarea x-ref="text" readonly hidden aria-hidden="true" tabindex="-1">{{ $text }}</textarea>
        <button type="button" class="portal-rota-tabs__tab" x-on:click="
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText($refs.text.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })
            } else {
                $refs.text.hidden = false; $refs.text.focus(); $refs.text.select()
            }
        ">
            <span x-show="!copied">Copy as text</span><span x-show="copied" x-cloak>Copied</span>
        </button>
        <a class="portal-rota-tabs__tab" href="{{ $portalUrl }}">Open in the portal</a>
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
