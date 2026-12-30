<?php

use App\Http\Controllers\CameraEventImageController;
use App\Http\Controllers\DahuaSetupController;
use App\Http\Controllers\DahuaWebhookController;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => to_route(auth()->check() ? 'filament.admin.pages.dashboard' : 'login'))->name('home');

Route::middleware('auth')->group(function () {
    // Keep existing bookmarks without exposing a second administration panel.
    Route::get('/dashboard', fn () => to_route('filament.admin.pages.dashboard'))->name('dashboard');
    foreach (['cameras', 'clients'] as $resource) {
        Route::get("/{$resource}", function () use ($resource) {
            $page = request()->integer('page');

            return to_route("filament.admin.resources.{$resource}.index", $page > 1 ? ['page' => $page] : []);
        })->name("{$resource}.index");
    }
    Route::get('/cameras/{camera}/rules', fn (string $camera) => to_route('cameras.rules', $camera))->whereNumber('camera');
    Route::get('/events', fn () => to_route('events.index'));
    Route::get('/settings', fn () => to_route('profile.edit'));
    foreach (['profile', 'security', 'appearance', 'max-bot'] as $page) {
        Route::get("/settings/{$page}", fn () => to_route("{$page}.edit"));
    }
});

// Keep the existing named routes for Livewire pages and the private JPEG URLs.
$admin = Filament::getPanel('admin');
Route::middleware([...$admin->getMiddleware(), ...$admin->getAuthMiddleware()])->group(function () use ($admin) {
    Route::prefix($admin->getPath())->group(function () {
        Route::prefix('connect-device')->name('dahua.setup.')->controller(DahuaSetupController::class)->group(function () {
            Route::post('discover', 'discover')->middleware('throttle:10,1')->name('discover');
            Route::post('recipient', 'recipient')->middleware('throttle:30,1')->name('recipient');
            Route::post('preview', 'preview')->name('preview');
            Route::post('save', 'save')->name('save');
            Route::post('cancel', 'cancel')->name('cancel');
        });
        Route::livewire('/cameras/{camera}/rules', 'pages::cameras.rules')->whereNumber('camera')->name('cameras.rules');
        Route::livewire('/events', 'pages::events.index')->name('events.index');
        require __DIR__ . '/settings.php';
    });

    Route::get('/events/{cameraEvent}/images/{image}', CameraEventImageController::class)
        ->whereNumber(['cameraEvent', 'image'])->name('events.images.show');
});

Route::get('/webhooks/dahua', DahuaWebhookController::class)
    ->middleware('throttle:dahua-webhook')
    ->name('dahua.webhook');
