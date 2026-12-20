<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\PasswordLogin;
use App\Filament\Portal\Pages\Auth\AcceptInvite;
use App\Filament\Portal\Pages\Home;
use App\Http\Controllers\Portal\AgendaShareController;
use App\Http\Controllers\Portal\ShareController;
use App\Http\Middleware\ApplyIntegrationConfig;
use App\Http\Middleware\AuthenticatePortal;
use App\Integrations\SignIn\SocialitePluginFactory;
use App\Livewire\Portal\PublicRota;
use App\Portal\PortalAssets;
use App\Portal\PortalBranding;
use App\Portal\PortalHosts;
use App\Portal\PortalNavigation;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class PortalPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('portal')
            ->domain(PortalHosts::portal())
            ->path('')
            ->brandName(fn (): string => PortalBranding::siteName())
            ->brandLogo(fn (): ?string => PortalBranding::logoUrl())
            ->brandLogoHeight('2.5rem')
            ->favicon(fn (): ?string => PortalBranding::faviconUrl())
            ->maxContentWidth(Width::SevenExtraLarge)
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => '<link rel="preconnect" href="https://fonts.bunny.net">'
                .'<link rel="stylesheet" href="https://fonts.bunny.net/css?family=playfair-display:600,700">'
                .'<link rel="stylesheet" href="'.e(PortalAssets::css()).'">')
            ->login(Login::class)
            ->passwordReset()
            ->profile(EditProfile::class, isSimple: false)
            ->topNavigation()
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => PortalNavigation::build($builder))
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE, fn (): ?\Illuminate\Contracts\View\View => session()->has(AuthenticatePortal::REFUSED_FLASH)
                ? view('filament.portal.refused', ['message' => session(AuthenticatePortal::REFUSED_FLASH)])
                : null)
            ->plugin(SocialitePluginFactory::make(mayRegister: false))
            ->colors(fn (): array => ['primary' => Color::hex(PortalBranding::primaryColor())])
            ->discoverResources(in: app_path('Filament/Portal/Resources'), for: 'App\\Filament\\Portal\\Resources')
            ->discoverPages(in: app_path('Filament/Portal/Pages'), for: 'App\\Filament\\Portal\\Pages')
            ->pages([
                Home::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                ApplyIntegrationConfig::class,
            ])
            // The login page links here when single sign-on is usable.
            ->routes(function (): void {
                Route::get('login/password', PasswordLogin::class)
                    ->middleware('guest')
                    ->name(PasswordLogin::ROUTE);
                Route::get('invite/{token}', AcceptInvite::class)
                    ->middleware('guest')
                    ->name(AcceptInvite::ROUTE);
                Route::get('share/{token}', ShareController::class)
                    ->name(ShareController::ROUTE);
                Route::get('agenda/{token}', AgendaShareController::class)
                    ->middleware('throttle:60,1')
                    ->name(AgendaShareController::ROUTE);
                Route::get('r/{token}', PublicRota::class)
                    ->middleware('throttle:60,1')
                    ->name('public-rota');
            })
            ->authMiddleware([
                AuthenticatePortal::class,
            ], isPersistent: true);
    }
}
