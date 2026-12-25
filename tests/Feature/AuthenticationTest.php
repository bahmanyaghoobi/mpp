<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Guests and unverified users cannot access the application.
     *
     * @return void
     */
    public function test_access_requires_authentication_and_a_verified_email(): void
    {
        $this->get('/')->assertRedirect(route('login'));

        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->get('/')->assertRedirect(route('verification.notice'));
        $this->get(route('verification.notice'))->assertOk()->assertSee($user->email);
    }

    /**
     * Livewire updates remain protected if verification is revoked after loading.
     *
     * @return void
     */
    public function test_livewire_updates_require_a_verified_email(): void
    {
        $user = User::factory()->create();
        $page = $this->actingAs($user)->get('/')->assertOk();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches));
        $snapshot = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
        $user->forceFill(['email_verified_at' => null])->save();

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => 'increment', 'params' => []]],
            ]],
        ], ['X-Livewire' => ''])->assertForbidden();
    }

    /**
     * Authentication screens do not reveal the application's identity.
     *
     * @return void
     */
    public function test_authentication_screens_are_neutral(): void
    {
        config(['app.name' => 'Private Application Identity']);

        foreach (['login', 'register', 'password.request'] as $route) {
            $this->get(route($route))->assertOk()->assertDontSee('Private Application Identity')->assertDontSee('Welcome to mpp');
        }

        $this->get(route('password.reset', ['token' => 'example', 'email' => 'person@example.com']))
            ->assertOk()->assertSee('person@example.com')->assertDontSee('Private Application Identity');
    }

    /**
     * Registration creates an unverified account and sends a verification link.
     *
     * @return void
     */
    public function test_registration_sends_verification_and_requires_verification(): void
    {
        Notification::fake();

        $this->post(route('register.store'), [
            'name' => 'Example User',
            'email' => 'PERSON@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect('/');

        $user = User::where('email', 'person@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check('password123', $user->password));
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->get('/')->assertRedirect(route('verification.notice'));
    }

    /**
     * Registration rejects a password that does not meet the configured rules.
     *
     * @return void
     */
    public function test_registration_rejects_an_invalid_password(): void
    {
        Notification::fake();

        $this->post(route('register.store'), [
            'name' => 'Example User',
            'email' => 'person@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'person@example.com']);
        $this->assertGuest();
        Notification::assertNothingSent();
    }

    /**
     * Verification rejects invalid signatures and accepts a valid signed link.
     *
     * @return void
     */
    public function test_signed_email_verification_unlocks_the_application(): void
    {
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $this->actingAs($user)->get($url.'&changed=1')->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->get($url)->assertRedirect('/?verified=1');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->get('/')->assertOk();
    }

    /**
     * Users can request another verification link and see a readable status.
     *
     * @return void
     */
    public function test_verification_link_can_be_resent(): void
    {
        $user = User::factory()->unverified()->create();
        Notification::fake();

        $this->actingAs($user)->from(route('verification.notice'))
            ->post(route('verification.send'))->assertRedirect(route('verification.notice'));
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->get(route('verification.notice'))->assertSee('A new verification link has been sent');
    }

    /**
     * Valid credentials sign in and logout ends the session.
     *
     * @return void
     */
    public function test_login_and_logout_use_the_account_credentials(): void
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    /**
     * Repeated failed sign-in attempts are throttled.
     *
     * @return void
     */
    public function test_repeated_login_attempts_are_throttled(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), ['email' => $user->email, 'password' => 'incorrect']);
        }

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests();
        $this->assertGuest();
    }

    /**
     * Password recovery sends a reset link to the matching account.
     *
     * @return void
     */
    public function test_password_reset_link_is_sent(): void
    {
        $user = User::factory()->create();
        Notification::fake();

        $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect(route('password.request'))->assertSessionHas('status');
        Notification::assertSentTo($user, ResetPassword::class);
    }

    /**
     * Password reset requires a valid token and persists the new password.
     *
     * @return void
     */
    public function test_password_reset_rejects_an_invalid_token_and_accepts_a_valid_token(): void
    {
        $user = User::factory()->create();
        $payload = [
            'email' => $user->email,
            'password' => 'new-password123',
            'password_confirmation' => 'new-password123',
        ];

        $this->post(route('password.update'), ['token' => 'invalid'] + $payload)
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));

        $token = Password::createToken($user);
        $this->post(route('password.update'), ['token' => $token] + $payload)
            ->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('new-password123', $user->fresh()->password));
    }
}
