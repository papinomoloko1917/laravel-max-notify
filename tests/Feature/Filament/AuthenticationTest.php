<?php

use App\Models\Camera;
use App\Models\User;
use Filament\Panel;

test('panel pages redirect guests to the Fortify login', function () {
    foreach (['/admin', '/admin/cameras', '/admin/clients', '/admin/cameras/create'] as $path) {
        $this->get($path)->assertRedirect(route('login'));
    }

    $this->get(route('login'))->assertOk();
});

test('Fortify login and logout share one session with Filament and the existing pages', function () {
    $user = User::factory()->unverified()->create();

    $this->get('/admin')->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(url('/admin'));

    $this->assertAuthenticatedAs($user, 'web');

    $this->get('/admin')->assertOk()->assertSee('action="' . route('logout') . '"', false);

    foreach (['filament.admin.pages.dashboard', 'filament.admin.resources.cameras.index', 'filament.admin.resources.clients.index', 'events.index'] as $routeName) {
        $this->get(route($routeName))->assertOk();
    }

    $this->get(route('max-bot.edit'))->assertRedirect(route('password.confirm'));
    $this->get('/admin')->assertOk();

    $this->post(route('logout'))->assertRedirect(route('home'));
    $this->assertGuest('web');
    $this->get('/admin')->assertRedirect(route('login'));
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('no separate Filament registration, login or password reset is exposed', function () {
    foreach (['/register', '/admin/register', '/admin/login', '/admin/password-reset/request'] as $path) {
        $this->get($path)->assertNotFound();
    }

    $this->get(route('password.request'))->assertOk();
});

test('Filament enforces the user panel access decision', function () {
    $user = User::factory()->create();

    expect($user->canAccessPanel(Panel::make()->id('admin')))->toBeTrue()
        ->and($user->canAccessPanel(Panel::make()->id('other')))->toBeFalse();

    $deniedUser = new class extends User
    {
        public function canAccessPanel(Panel $panel): bool
        {
            return false;
        }
    };
    $deniedUser->setRawAttributes($user->getAttributes(), sync: true);

    $this->actingAs($deniedUser, 'web')->withSession(['auth.password_confirmed_at' => time()]);
    foreach (['/admin', '/admin/events', '/admin/settings/max-bot', '/admin/settings/profile'] as $path) {
        $this->get($path)->assertForbidden();
    }
});

test('old administration bookmarks only redirect to the corresponding panel pages', function () {
    $camera = Camera::factory()->create();
    $paths = [
        '/dashboard' => '/admin',
        '/cameras?page=2' => '/admin/cameras?page=2',
        '/clients' => '/admin/clients',
        "/cameras/{$camera->id}/rules" => "/admin/cameras/{$camera->id}/rules",
        '/events' => '/admin/events',
        '/settings' => '/admin/settings/profile',
        '/settings/profile' => '/admin/settings/profile',
        '/settings/security' => '/admin/settings/security',
        '/settings/appearance' => '/admin/settings/appearance',
        '/settings/max-bot' => '/admin/settings/max-bot',
    ];

    foreach (array_keys($paths) as $path) {
        $this->get($path)->assertRedirect(route('login'));
    }

    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);
    foreach ($paths as $path => $destination) {
        $this->get($path)->assertRedirect($destination);
        $this->get($destination)->assertOk()
            ->assertSee('fi-panel-admin', false)
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertDontSee('ui-avatars.com', false)
            ->assertSee('Настройки')->assertSee(route('max-bot.edit'))
            ->assertSee('/admin/dahua-devices')
            ->assertDontSee('href="' . url('/cameras') . '"', false);
    }
});
