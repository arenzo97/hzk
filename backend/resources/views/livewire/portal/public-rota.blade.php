<div class="portal-public">
    <h1>{{ $rota->name }}</h1>
    @if ($rota->description)<p>{{ $rota->description }}</p>@endif

    @if ($notice)
        <p class="portal-public__hint" role="status">{{ $notice }}</p>
    @endif

    @if ($person === null)
        <h2>Who are you?</h2>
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
            <h2>{{ $person->name }}</h2>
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
