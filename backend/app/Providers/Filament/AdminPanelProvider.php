<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\PasswordLogin;
use App\Http\Controllers\Integrations\FacebookConnectController;
use App\Http\Controllers\Integrations\LinkAccountController;
use App\Http\Middleware\ApplyIntegrationConfig;
use App\Integrations\SignIn\SocialitePluginFactory;
use App\Models\SiteSetting;
use App\Portal\PortalHosts;
use App\Support\AdminFavicon;
use Filament\Http\Middleware\Authenticate;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->navigationGroups([
                NavigationGroup::make()
                    ->label('Website'),
                NavigationGroup::make()
                    ->label('Portal'),
                NavigationGroup::make()
                    ->label('Settings'),
            ])
            ->brandName(fn (): string => SiteSetting::query()->oldest('id')->value('site_name') ?: config('app.name'))
            // The website's favicon (Site settings → Browser) with a gear badge, to tell the tabs apart.
            ->favicon(fn (): ?string => AdminFavicon::url(SiteSetting::query()->oldest('id')->first()?->favicon))
            ->default()
            ->id('admin')
            ->domain(PortalHosts::admin())
            ->path('')
            // Single sign-on first; the password form moves to /login/password when SSO is usable.
            ->login(Login::class)
            ->profile(EditProfile::class, isSimple: false)
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
                Widgets\FilamentInfoWidget::class,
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
            ->plugins([
                FilamentShieldPlugin::make()
                  ->navigationGroup('Settings'),
                SocialitePluginFactory::make(mayRegister: true),
            ])
            // Guest routes, inside the panel middleware like the login route.
            ->routes(function (): void {
                Route::get('login/password', PasswordLogin::class)
                    ->middleware('guest')
                    ->name(PasswordLogin::ROUTE);
            })
            ->authMiddleware([
                Authenticate::class,
            ])
            // Linking a sign-in account from the profile page. The {provider} parameter
            // lets ApplyIntegrationConfig 404 these routes when the integration is off.
            ->authenticatedRoutes(function (): void {
                Route::get('integrations/{provider}/link', [LinkAccountController::class, 'redirect'])
                    ->name('integrations.link');
                Route::get('integrations/{provider}/link/callback', [LinkAccountController::class, 'callback'])
                    ->name('integrations.link.callback');
                // Facebook connect: fixed paths, so they are not tied to a sign-in provider.
                Route::get('integrations/facebook/connect', [FacebookConnectController::class, 'redirect'])
                    ->name('integrations.facebook.connect');
                Route::get('integrations/facebook/connect/callback', [FacebookConnectController::class, 'callback'])
                    ->name('integrations.facebook.callback');
            });
    }
}
