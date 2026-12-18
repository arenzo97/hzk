{{-- After a pick or "Not you?" the clicked button is gone: the component asks for focus on the new view's heading. --}}
<div class="portal-public" x-on:portal-focus.window="setTimeout(() => document.getElementById($event.detail.id)?.focus(), 0)">
    <h1>{{ $rota->name }}</h1>
    @if ($rota->description)<p>{{ $rota->description }}</p>@endif

    {{-- Both status regions stay in the page so their text changes are announced. --}}
    <p class="portal-public__hint portal-public__notice" role="status">{{ $notice }}</p>
    <p class="sr-only" role="status" aria-live="polite">{{ $announcement }}</p>

    @if ($person === null)
        <h2 id="public-rota-who" tabindex="-1">Who are you?</h2>
        @if ($people->isEmpty())
            <p class="portal-public__hint">There is nobody to choose here.</p>
        @else
            <ul class="portal-public__people">
                @foreach ($people as $candidate)
                    <li wire:key="person-{{ $candidate->id }}">
                        <button type="button" wire:click="pick({{ $candidate->id }})">{{ $candidate->name }}</button>
                    </li>
                @endforeach
            </ul>
        @endif
        <p class="portal-public__hint"><a href="{{ $signInUrl }}">Have an account? Sign in</a></p>
    @else
        <div class="portal-public__bar">
            <h2 id="public-rota-person" tabindex="-1">{{ $person->name }}</h2>
            <button type="button" class="portal-public__back" wire:click="back">Not you? Choose again</button>
        </div>

        <h3>Availability</h3>
        <div class="portal-month">
            @include('livewire.portal.partials.availability-month', ['cycleAction' => 'cycle'])
        </div>

        <h3>Rota</h3>
        @if ($table === null)
            <p class="portal-rota-empty">Nothing has been published yet.</p>
        @else
            @include('filament.portal.partials.published-rota', ['rota' => $rota, 'table' => $table, 'me' => $person->id])
        @endif
    @endif
</div>
