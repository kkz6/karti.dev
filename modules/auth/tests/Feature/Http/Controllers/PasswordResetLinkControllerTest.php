<?php

declare(strict_types=1);

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Modules\Auth\Models\User;

uses(RefreshDatabase::class);

test('forgot password page can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertStatus(200);
    $response->assertInertia(fn ($page) => $page
        ->component('auth::forgot-password')
    );
});

test('password reset link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $response = $this->post(route('password.email'), [
        'email' => $user->email,
    ]);

    $response->assertSessionHas('status', 'If this address is registered, we’ll send a password reset link.');
    Notification::assertSentTo($user, ResetPassword::class);
    $this->get(route('password.request'))->assertInertia(fn ($page) => $page
        ->where('notifications.0.message', 'If this address is registered, we’ll send a password reset link.')
    );
});

test('password reset link cannot be requested with invalid email', function () {
    $response = $this->post(route('password.email'), [
        'email' => 'invalid-email',
    ]);

    $response->assertSessionHasErrors('email');
});

test('unknown addresses get the same confirmation without sending a reset', function () {
    Notification::fake();

    $response = $this->post(route('password.email'), [
        'email' => 'nonexistent@example.com',
    ]);

    $response->assertSessionHas('status', 'If this address is registered, we’ll send a password reset link.');
    Notification::assertNothingSent();
});

test('the password reset confirmation follows the selected locale', function () {
    Notification::fake();
    $this->withUnencryptedCookie('locale', 'ja')
        ->post(route('password.email'), ['email' => 'unknown@example.com'])
        ->assertSessionHas('status', 'ご登録のメールアドレスにパスワード再設定用のリンクをお送りします。');
});
