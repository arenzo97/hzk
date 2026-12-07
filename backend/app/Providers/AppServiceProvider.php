<?php

namespace App\Providers;

use App\Integrations\IntegrationRegistry;
use App\Integrations\Mail\GraphTransportFactory;
use App\Integrations\Microsoft\MicrosoftProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(IntegrationRegistry::class);
        $this->app->singleton(GraphTransportFactory::class, fn (): GraphTransportFactory => new GraphTransportFactory);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(SocialiteWasCalled::class, fn (SocialiteWasCalled $event) => $event->extendSocialite('microsoft', MicrosoftProvider::class));
    }
}
