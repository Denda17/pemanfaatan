<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Setelah 5 kali gagal, kombinasi email dan IP dikunci 15 menit; status nonaktif tidak bocor tanpa kata sandi benar.
 */
class LoginLockoutTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('login');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    private function failLogins(string $email, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->post('/masuk', ['email' => $email, 'password' => 'salah']);
        }
    }

    public function test_fifth_failure_locks_for_fifteen_minutes_even_with_correct_password(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'SandiBenar12345']);

        $this->failLogins($user->email, 4);
        $this->post('/masuk', ['email' => $user->email, 'password' => 'salah'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('Terlalu banyak', session('errors')->first('email'));

        // Lewat jendela 1 menit milik throttle per menit, kunci 15 menit tetap berlaku.
        $this->travel(2)->minutes();
        $this->post('/masuk', ['email' => $user->email, 'password' => 'SandiBenar12345'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(14)->minutes();
        $this->post('/masuk', ['email' => $user->email, 'password' => 'SandiBenar12345'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_lock_message_is_the_same_for_unknown_email(): void
    {
        $this->failLogins('tidak.ada@example.test', 5);
        $this->travel(2)->minutes();

        $this->post('/masuk', ['email' => 'tidak.ada@example.test', 'password' => 'salah'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('Terlalu banyak', session('errors')->first('email'));
    }

    public function test_successful_login_resets_the_failure_counter(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'SandiBenar12345']);

        $this->failLogins($user->email, 4);
        $this->post('/masuk', ['email' => $user->email, 'password' => 'SandiBenar12345'])->assertRedirect();
        $this->post('/keluar');

        $this->travel(2)->minutes();
        $this->failLogins($user->email, 4);
        $this->post('/masuk', ['email' => $user->email, 'password' => 'SandiBenar12345'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_inactive_status_is_only_revealed_with_the_correct_password(): void
    {
        $inactive = User::factory()->create(['role' => 'peminat', 'is_active' => false, 'password' => 'SandiBenar12345']);

        $this->post('/masuk', ['email' => $inactive->email, 'password' => 'salah'])
            ->assertSessionHasErrors(['email' => 'Alamat email atau kata sandi yang Anda masukkan salah.']);

        $this->travel(2)->minutes();
        $this->post('/masuk', ['email' => $inactive->email, 'password' => 'SandiBenar12345'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('dinonaktifkan', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_lock_is_per_email_and_ip_so_another_account_is_unaffected(): void
    {
        $victim = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'SandiBenar12345']);
        $other = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'SandiBenar12345']);

        $this->failLogins($victim->email, 5);
        $this->travel(2)->minutes();

        $this->post('/masuk', ['email' => $other->email, 'password' => 'SandiBenar12345'])->assertRedirect();
        $this->assertAuthenticatedAs($other);

        $this->post('/keluar');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/masuk', ['email' => $victim->email, 'password' => 'SandiBenar12345'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($victim);
    }
}
