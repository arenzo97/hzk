@php
    $inline = $inline ?? false;
    $me = $me ?? null;
    $people = fn (array $role): string => collect($role['people'])
        ->map(fn (array $p): string => ($me !== null && ($p['person_id'] ?? null) === $me ? '<mark class="portal-cal__me">'.e($p['name']).'</mark>' : e($p['name']))
            .(filled($p['note'] ?? null) ? ' ('.e($p['note']).')' : ''))
        ->join(', ');
@endphp
<div @class(['calendar-module', 'calendar-module-rota', 'is-inline' => $inline])>
    <h4>{{ $module->name }}</h4>
    @foreach ($rotas as $rota)
        @if (! $inline || count($rotas) > 1)
            <p><strong>{{ $rota['name'] }}</strong></p>
        @endif
        <ul>
            @foreach ($rota['roles'] as $role)
                <li><span class="calendar-module__role">{{ $role['name'] }}</span>@unless ($inline):@endunless {!! $people($role) !!}</li>
            @endforeach
        </ul>
    @endforeach
</div>
