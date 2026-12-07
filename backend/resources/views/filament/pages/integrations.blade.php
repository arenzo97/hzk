<x-filament-panels::page>
    <style>
        .hzk-integrations-grid { display: grid; grid-template-columns: 1fr; gap: 1.5rem; }
        @media (min-width: 1024px) { .hzk-integrations-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        .hzk-integration-card { display: block; height: 100%; text-decoration: none; }
        .hzk-integration-card:hover, .hzk-integration-card:focus-visible { opacity: .85; }
        .hzk-integration-head { display: flex; align-items: center; gap: .75rem; margin-bottom: .75rem; }
        .hzk-integration-logo { width: 2.5rem; height: 2.5rem; object-fit: contain; flex-shrink: 0; }
        .hzk-integration-icon { width: 2.5rem; height: 2.5rem; flex-shrink: 0; }
        .hzk-integration-badges { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; }
    </style>

    <div class="hzk-integrations-grid">
        @foreach ($this->getCards() as $card)
            <a href="{{ $card['url'] }}" class="hzk-integration-card">
                <x-filament::section>
                    <div class="hzk-integration-head">
                        @if ($card['logo'])
                            <img src="{{ $card['logo'] }}" alt="{{ $card['label'] }} logo" class="hzk-integration-logo">
                        @else
                            <x-filament::icon :icon="$card['icon']" class="hzk-integration-icon" />
                        @endif
                        <span class="fi-section-header-heading">{{ $card['label'] }}</span>
                    </div>

                    <p class="fi-section-header-description">{{ $card['description'] }}</p>

                    <div class="hzk-integration-badges">
                        @foreach ($card['capabilities'] as $capability)
                            <x-filament::badge
                                :color="$capability['on'] ? 'success' : 'gray'"
                                :icon="$capability['on'] ? 'heroicon-m-check' : 'heroicon-m-minus'"
                            >
                                {{ $capability['label'] }}<span class="sr-only">: {{ $capability['on'] ? 'on' : 'off' }}</span>
                            </x-filament::badge>
                        @endforeach
                        <x-filament::badge :color="$card['statusColor']">{{ $card['status']->value }}</x-filament::badge>
                        @if ($card['expiresSoon'])
                            <x-filament::badge color="danger">Secret expires soon</x-filament::badge>
                        @endif
                    </div>
                </x-filament::section>
            </a>
        @endforeach
    </div>
</x-filament-panels::page>
