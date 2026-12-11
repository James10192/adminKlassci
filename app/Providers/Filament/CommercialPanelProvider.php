<?php
namespace App\Providers\Filament;

use App\Filament\Resources\AcquisitionLeadResource;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class CommercialPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('commercial')->path('commercial')->authGuard('commercial')->login()
            ->brandName('KLASSCI Commercial')
            ->brandLogo(asset('images/LOGO-KLASSCI-PNG.png'))->brandLogoHeight('2.5rem')
            ->colors(['primary'=>Color::hex('#0453cb'),'gray'=>Color::Slate])
            ->defaultAvatarProvider(\App\Support\Avatar\InitialesAvatarProvider::class)
            ->renderHook('panels::styles.after',fn()=>'<link rel="stylesheet" href="'.e(asset('css/klassci-admin-utilities.css')).'"><link rel="stylesheet" href="'.e(asset('css/klassci-admin-theme.css')).'">')
            ->sidebarCollapsibleOnDesktop()->maxContentWidth('full')
            // Explicit allowlist, never discover master resources/widgets.
            ->resources([AcquisitionLeadResource::class])
            ->middleware([EncryptCookies::class,AddQueuedCookiesToResponse::class,StartSession::class,AuthenticateSession::class,ShareErrorsFromSession::class,VerifyCsrfToken::class,SubstituteBindings::class,DisableBladeIconComponents::class,DispatchServingFilamentEvent::class])
            ->authMiddleware([Authenticate::class],isPersistent:true);
    }
}
