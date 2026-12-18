<?php

use App\Models\MaxBotSetting;
use App\Models\User;
use App\Services\MaxClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('max bot settings require authentication and password confirmation', function () {
    $this->get(route('max-bot.edit'))
        ->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create())
        ->get(route('max-bot.edit'))
        ->assertRedirect(route('password.confirm'));
});

test('max bot settings page displays connected bot without exposing its token', function () {
    $user = User::factory()->create();

    MaxBotSetting::create([
        'id' => MaxBotSetting::CURRENT_ID,
        'token' => 'secret-token',
        'bot_user_id' => 12345,
        'bot_name' => 'Notify Bot',
        'bot_username' => 'notify_bot',
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('max-bot.edit'))
        ->assertOk()
        ->assertSee('Notify Bot')
        ->assertSee('@notify_bot')
        ->assertDontSee('secret-token');
});

test('valid token replaces the global max bot setting', function () {
    Http::preventStrayRequests();

    config(['services.max.base_url' => 'https://platform-api2.max.ru']);

    Http::fake([
        'https://platform-api2.max.ru/me' => Http::response([
            'user_id' => 67890,
            'name' => 'New Bot',
            'username' => 'new_bot',
            'is_bot' => true,
        ]),
    ]);

    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.max-bot')
        ->set('token', 'new-secret-token')
        ->call('updateBot')
        ->assertHasNoErrors()
        ->assertSet('token', '')
        ->assertSet('botName', 'New Bot')
        ->assertSet('botUsername', 'new_bot')
        ->assertSet('botUserId', 67890);

    $setting = MaxBotSetting::findOrFail(MaxBotSetting::CURRENT_ID);

    expect($setting->token)->toBe('new-secret-token')
        ->and($setting->bot_user_id)->toBe(67890)
        ->and($setting->bot_name)->toBe('New Bot')
        ->and($setting->bot_username)->toBe('new_bot')
        ->and(DB::table('max_bot_settings')->where('id', MaxBotSetting::CURRENT_ID)->value('token'))
        ->not->toBe('new-secret-token');

    Http::assertSent(
        fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://platform-api2.max.ru/me'
            && $request->hasHeader('Authorization', 'new-secret-token'),
    );
});

test('invalid token does not replace the current bot', function () {
    Http::preventStrayRequests();

    config(['services.max.base_url' => 'https://platform-api2.max.ru']);

    $setting = MaxBotSetting::create([
        'id' => MaxBotSetting::CURRENT_ID,
        'token' => 'working-token',
        'bot_user_id' => 12345,
        'bot_name' => 'Current Bot',
        'bot_username' => 'current_bot',
    ]);

    Http::fake([
        'https://platform-api2.max.ru/me' => Http::response([], 401),
    ]);

    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.max-bot')
        ->set('token', 'invalid-token')
        ->call('updateBot')
        ->assertHasErrors(['token'])
        ->assertSet('token', '');

    expect($setting->refresh()->token)->toBe('working-token')
        ->and($setting->bot_name)->toBe('Current Bot');
});

test('MAX failures show actionable local messages without logging the token or the remote body', function (int $status, string $message) {
    $secret = 'fixture-sensitive-token';
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged) {
        $logged[] = [$event->message, $event->context];
    });
    Http::fake(['https://platform-api2.max.ru/me' => Http::response(['message' => 'remote-body-' . $secret], $status)]);
    $this->actingAs(User::factory()->create());
    Livewire::test('pages::settings.max-bot')
        ->set('token', $secret)
        ->call('updateBot')
        ->assertHasErrors(['token'])
        ->assertSet('token', '')
        ->assertSee($message)
        ->assertDontSee($secret)
        ->assertDontSee('remote-body-');
    expect(json_encode($logged))->not->toContain($secret);
    $this->assertDatabaseCount('max_bot_settings', 0);
})->with([
    [401, 'MAX отклонил токен'],
    [403, 'MAX запретил доступ'],
    [429, 'Слишком много запросов'],
    [503, 'Ошибка API MAX'],
]);

test('missing CA is distinguished from a rejected token in the panel', function () {
    config(['services.max.bot_ca_bundle' => null]);
    Http::fake();
    $this->actingAs(User::factory()->create());
    Livewire::test('pages::settings.max-bot')
        ->set('token', 'fixture-secret')
        ->call('updateBot')
        ->assertSet('token', '')
        ->assertSee('Недоступен доверенный сертификат MAX')
        ->assertDontSee('fixture-secret');
    Http::assertNothingSent();
});

test('MAX connection errors distinguish TLS verification from network outages', function (string $reason, string $message) {
    $this->mock(MaxClient::class)->shouldReceive('inspectBot')->once()
        ->andThrow(new ConnectionException($reason));
    $this->actingAs(User::factory()->create());
    Livewire::test('pages::settings.max-bot')
        ->set('token', 'synthetic-only')
        ->call('updateBot')
        ->assertSet('token', '')
        ->assertSee($message)
        ->assertDontSee('synthetic-only')
        ->assertDontSee($reason);
})->with([
    ['outbound_tls_verification_failed', 'Не удалось проверить TLS-сертификат MAX'],
    ['outbound_connection_failed', 'Нет соединения с MAX'],
]);

test('credentials containing a newline cannot reach the MAX request headers', function () {
    Http::fake();
    $this->actingAs(User::factory()->create());
    Livewire::test('pages::settings.max-bot')
        ->set('token', "fixture-token\r\nX-Test: injected")
        ->call('updateBot')
        ->assertSet('token', '')
        ->assertSee('Вставьте только токен бота')
        ->assertDontSee('fixture-token');
    Http::assertNothingSent();
});
