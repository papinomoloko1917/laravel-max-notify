<?php

use Illuminate\Support\Facades\Route;

Route::prefix('settings')->group(function () {
    Route::get('/', fn () => to_route('profile.edit'));
    Route::livewire('profile', 'pages::settings.profile')->name('profile.edit');
    Route::livewire('appearance', 'pages::settings.appearance')->name('appearance.edit');

    Route::middleware('password.confirm')->group(function () {
        Route::livewire('security', 'pages::settings.security')->name('security.edit');
        Route::livewire('max-bot', 'pages::settings.max-bot')->name('max-bot.edit');
    });
});
