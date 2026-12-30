<?php

namespace App\Providers\Filament;

use App\Filament\Pages\ConnectDevice;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Subscriptions;
use App\Filament\Resources\Cameras\CameraResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\DahuaDevices\DahuaDeviceResource;
use App\Http\Middleware\SetAdminLocale;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

use function Filament\Support\original_request;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('MAX Notify')
            ->authGuard('web')
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action->url(fn (): string => route('profile.edit')),
                'logout' => fn (Action $action): Action => $action->url(fn (): string => route('logout')),
            ])
            ->databaseTransactions()
            ->resources([DahuaDeviceResource::class, CameraResource::class, ClientResource::class])
            ->pages([Dashboard::class, Subscriptions::class, ConnectDevice::class])
            ->navigationItems([
                NavigationItem::make('События')->sort(40)
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->activeWhen(fn (): bool => original_request()->routeIs('events.index'))
                    ->url(fn (): string => route('events.index')),
                NavigationItem::make('Настройки')->sort(50)
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->activeWhen(fn (): bool => original_request()->routeIs('max-bot.edit'))
                    ->url(fn (): string => route('max-bot.edit')),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                SetAdminLocale::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class], isPersistent: true);
    }
}
