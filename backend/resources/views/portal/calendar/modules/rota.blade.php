<div class="calendar-module calendar-module-rota">
    <h4>{{ $module->name }}</h4>
    @foreach ($rotas as $rota)
        <p><strong>{{ $rota['name'] }}</strong></p>
        <ul>
            @foreach ($rota['roles'] as $role)
                <li>{{ $role['name'] }}: {{ collect($role['people'])->map(fn ($p) => $p['name'].(filled($p['note'] ?? null) ? ' ('.$p['note'].')' : ''))->join(', ') }}</li>
            @endforeach
        </ul>
    @endforeach
</div>
