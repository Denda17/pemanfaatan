<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use DatabaseTransactions;

    public function test_login_page_links_to_forgot_password_and_pages_render(): void
    {
        $this->get(route('login'))->assertOk()->assertSee(route('password.request'));
        $this->get(route('password.request'))->assertOk();
        $this->get(route('password.reset', ['token' => 'abc', 'email' => 'a@b.test']))->assertOk()->assertSee('a@b.test');
    }

    public function test_active_user_receives_reset_link_and_response_is_generic(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        $known = $this->post(route('password.email'), ['email' => $user->email]);
        $unknown = $this->post(route('password.email'), ['email' => 'tidak-ada@example.test']);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $mail = $notification->toMail($user);

            return $mail->subject === 'Atur Ulang Kata Sandi - SIP-BMD Jabar'
                && str_contains($mail->actionUrl, '/atur-ulang-kata-sandi/'.$notification->token)
                && str_contains($mail->actionUrl, urlencode($user->email));
        });
        Notification::assertCount(1);
        $this->assertSame(session('success'), $known->getSession()->get('success'));
        $this->assertSame($known->getSession()->get('success'), $unknown->getSession()->get('success'));
        $unknown->assertSessionHasNoErrors();
    }

    public function test_inactive_user_receives_no_link(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => false]);

        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('success');

        Notification::assertNothingSent();
    }

    public function test_valid_token_changes_password_and_old_password_stops_working(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'password-lama-1']);
        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'password-baru-2',
            'password_confirmation' => 'password-baru-2',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('password-baru-2', $user->fresh()->password));
        $this->assertGuest();

        $this->post(route('login.submit'), ['email' => $user->email, 'password' => 'password-lama-1'])->assertSessionHasErrors('email');
        $this->post(route('login.submit'), ['email' => $user->email, 'password' => 'password-baru-2'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_token_is_single_use_and_bad_token_is_rejected(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'password-lama-1']);
        $token = Password::createToken($user);
        $payload = fn (string $t) => [
            'token' => $t, 'email' => $user->email,
            'password' => 'password-baru-2', 'password_confirmation' => 'password-baru-2',
        ];

        $this->post(route('password.update'), $payload('token-salah'))->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password-lama-1', $user->fresh()->password));

        $this->post(route('password.update'), $payload($token))->assertRedirect(route('login'));
        $this->post(route('password.update'), $payload($token))->assertSessionHasErrors('email');
    }

    public function test_inactive_user_cannot_reset_with_an_existing_token_and_short_password_is_rejected(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => false, 'password' => 'password-lama-1']);
        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token, 'email' => $user->email,
            'password' => 'password-baru-2', 'password_confirmation' => 'password-baru-2',
        ])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password-lama-1', $user->fresh()->password));

        $this->post(route('password.update'), [
            'token' => $token, 'email' => $user->email,
            'password' => 'pendek', 'password_confirmation' => 'pendek',
        ])->assertSessionHasErrors('password');
    }

    public function test_reset_request_is_rate_limited(): void
    {
        Notification::fake();

        foreach (range(1, 3) as $_) {
            $this->post(route('password.email'), ['email' => 'limit@example.test'])->assertSessionHas('success');
        }

        $this->post(route('password.email'), ['email' => 'limit@example.test'])->assertStatus(429);
    }
}
