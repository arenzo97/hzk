{{-- Copy of vendor/dutchcodingcompany/filament-socialite/resources/views/components/buttons.blade.php, changed only to show integration logos. Re-check after package upgrades. --}}
<div
    x-data="{}"
    x-load-css="[@js(\Filament\Support\Facades\FilamentAsset::getStyleHref('filament-socialite-styles', package: 'filament-socialite'))]"
>
    <div class="flex flex-col gap-y-6">
        @if ($messageBag->isNotEmpty())
            <div class="fi-fo-field">
                @foreach($messageBag->all() as $value)
                    <p class="fi-fo-field-wrp-error-message">{{ __($value) }}</p>
                @endforeach
            </div>
        @endif

        @if (count($visibleProviders))
            @if($showDivider)
                <div class="relative flex items-center justify-center text-center">
                    <div class="absolute border-t border-gray-200 w-full h-px"></div>
                    <p class="inline-block relative bg-white text-sm p-2 rounded-full font-medium text-gray-500 dark:bg-gray-800 dark:text-gray-100">
                        {{ __('filament-socialite::auth.login-via') }}
                    </p>
                </div>
            @endif

            <div class="grid @if(count($visibleProviders) > 1) grid-cols-2 @endif gap-4">
                @foreach($visibleProviders as $key => $provider)
                    @php($logo = app(\App\Integrations\IntegrationRegistry::class)->signInFor($key)?->logo())
                    <x-filament::button
                        :color="$provider->getColor()"
                        :outlined="$provider->getOutlined()"
                        :icon="$logo ? null : $provider->getIcon()"
                        tag="a"
                        :href="route($socialiteRoute, $key)"
                        :spa-mode="false"
                    >
                        @if ($logo)
                            <img src="{{ $logo }}" alt="" class="inline-block align-middle me-2" style="height:1.25rem;width:1.25rem">
                        @endif
                        {{ $provider->getLabel() }}
                    </x-filament::button>
                @endforeach
            </div>
        @else
            <span></span>
        @endif
    </div>
</div>
