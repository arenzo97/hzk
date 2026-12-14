<div class="calendar-module calendar-module-rota">
    <h4>{{ $module->name }}</h4>
    @foreach ($rotas as $rota)
        <p><strong>{{ $rota['name'] }}</strong></p>
        <ul>
            @foreach ($rota['roles'] as $role)
                <li>{{ $role['name'] }}: {{ collect($role['people'])->pluck('name')->join(', ') }}</li>
            @endforeach
        </ul>
    @endforeach
</div>
