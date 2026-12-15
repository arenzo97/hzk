<div wire:poll.5s.visible class="portal-answers">
    @if ($dates->isEmpty())
        <p>No dates yet. Add some on the Calendar tab.</p>
    @elseif ($members->isEmpty())
        <p>This section has no members.</p>
    @else
        <div class="portal-answers__scroll">
            <table class="portal-answers__table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        @foreach ($members as $member)
                            <th scope="col">{{ $member->name }}</th>
                        @endforeach
                        <th scope="col">Summary</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($dates as $date)
                        <tr>
                            <th scope="row">{{ $date->date->format('D j M Y') }}@if (filled($date->label)) <small>{{ $date->label }}</small>@endif</th>
                            @foreach ($members as $member)
                                @php($status = $answers->get($date->id.'-'.$member->id))
                                <td @class(['is-yes' => $status === 'available', 'is-no' => $status === 'unavailable'])>
                                    {{ $status === 'available' ? 'Yes' : ($status === 'unavailable' ? 'No' : '–') }}
                                </td>
                            @endforeach
                            @if ($rota->availability_mode === \App\Enums\AvailabilityMode::UnavailableOnly)
                                <td><span class="portal-answers__long">{{ $summary[$date->id]['unavailable'] }} unavailable</span><span class="portal-answers__short" aria-hidden="true">{{ $summary[$date->id]['unavailable'] }}N</span></td>
                            @else
                                <td><span class="portal-answers__long">{{ $summary[$date->id]['available'] }} yes, {{ $summary[$date->id]['unavailable'] }} no, {{ $summary[$date->id]['unanswered'] }} unanswered</span><span class="portal-answers__short" aria-hidden="true">{{ $summary[$date->id]['available'] }}Y {{ $summary[$date->id]['unavailable'] }}N {{ $summary[$date->id]['unanswered'] }}?</span></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
