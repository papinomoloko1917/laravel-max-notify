<?php

use App\Models\User;

test('home opens Fortify login for guests and the Filament dashboard for users', function () {
    $this->get(route('home'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('home'))->assertRedirect('/admin');
});
