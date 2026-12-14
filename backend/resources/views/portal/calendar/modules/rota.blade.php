@php
    $inline = $inline ?? false;
    $me = $me ?? null;
@endphp
<div @class(['calendar-module', 'calendar-module-rota', 'is-inline' => $inline])>
    <h4>{{ $module->name }}</h4>
    @foreach ($rotas as $rota)
        @if (! $inline || count($rotas) > 1)
            <p><strong>{{ $rota['name'] }}</strong></p>
        @endif
        <ul>
            @foreach ($rota['roles'] as $role)
                <li><span class="calendar-module__role">{{ $role['name'] }}</span>@foreach ($role['people'] as $p)<x-portal.person-badge :name="$p['name']" :note="$p['note'] ?? null" :highlight="$me !== null && ($p['person_id'] ?? null) === $me" />@endforeach</li>
            @endforeach
        </ul>
    @endforeach
</div>
