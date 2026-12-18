@php($announcement = $announcement ?? null)
@if ($announcement)
    <div class="portal-rota-announcement">{!! nl2br(e($announcement)) !!}</div>
@endif
@php($table = $table ?? null)
@php($me = $me ?? null)
@if ($table->rows->isEmpty())
    <p class="portal-rota-empty">Nothing has been published yet.</p>
@else
    @foreach ([['rows' => $table->upcoming(), 'past' => false], ['rows' => $table->past(), 'past' => true]] as $block)
        @continue($block['rows']->isEmpty())
        @if ($block['past'])
            <details class="portal-rota-past"><summary>Past dates ({{ $block['rows']->count() }})</summary>
        @endif
        <div class="portal-rota-table-wrap" tabindex="0" role="region" aria-label="Rota, {{ $block['past'] ? 'past' : 'upcoming' }} dates">
            <table class="portal-rota-table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        @foreach ($table->roles as $role)
                            <th scope="col">{{ $role !== '' ? $role : 'Team' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($block['rows'] as $row)
                        <tr>
                            <th scope="row">
                                {{ $row['date']->format('D j M Y') }}
                                @if ($row['label'])<span class="portal-rota-table__label">{{ $row['label'] }}</span>@endif
                            </th>
                            @foreach ($table->roles as $role)
                                <td>
                                    @foreach ($row['cells'][$role] ?? [] as $person)
                                        <span @class(['portal-rota-person', 'is-me' => $me !== null && $person['person_id'] === $me])>{{ $person['name'] }}@if (filled($person['note'] ?? null)) ({{ $person['note'] }})@endif</span>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($block['past'])
            </details>
        @endif
    @endforeach
@endif
