<p class="portal-rota-list__description">{{ \App\Portal\Rotas\RotaSummary::for($rota) }}</p>
@if (filled($rota->description))
    <p class="portal-rota-list__description">{{ $rota->description }}</p>
@endif
