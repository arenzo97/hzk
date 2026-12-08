<?php

namespace App\Providers;

use App\Integrations\IntegrationRegistry;
use App\Integrations\Mail\GraphTransportFactory;
use App\Integrations\Mail\IntegrationMailTransport;
use App\Integrations\Microsoft\MicrosoftProvider;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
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
        $this->app->singleton(IntegrationMailTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend(IntegrationMailTransport::NAME, fn (): IntegrationMailTransport => $this->app->make(IntegrationMailTransport::class));

        // Any sign-in (password or Microsoft): lets "Send welcome email" hide once someone has used their account.
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });

        Event::listen(SocialiteWasCalled::class, fn (SocialiteWasCalled $event) => $event->extendSocialite('microsoft', MicrosoftProvider::class));
    }
}
