<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class RateLimitingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('login');
    }

    public function test_login_is_blocked_after_five_failed_attempts_for_same_email(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/masuk', ['email' => $user->email, 'password' => 'salah-terus'])
                ->assertSessionHasErrors('email');
        }

        $this->post('/masuk', ['email' => $user->email, 'password' => 'salah-terus'])
            ->assertStatus(429);
    }

    public function test_correct_password_is_also_rejected_while_throttled(): void
    {
        $user = User::factory()->create([
            'role' => 'peminat',
            'is_active' => true,
            'password' => 'SandiBenar12345',
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/masuk', ['email' => $user->email, 'password' => 'salah']);
        }

        $this->post('/masuk', ['email' => $user->email, 'password' => 'SandiBenar12345'])
            ->assertStatus(429);
        $this->assertGuest();
    }

    public function test_throttled_login_for_one_email_does_not_block_another_email(): void
    {
        $blocked = User::factory()->create(['role' => 'peminat', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'peminat', 'is_active' => true, 'password' => 'SandiBenar12345']);

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->post('/masuk', ['email' => $blocked->email, 'password' => 'salah']);
        }

        $this->post('/masuk', ['email' => $other->email, 'password' => 'SandiBenar12345'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($other);
    }

    public function test_admin_login_endpoint_shares_the_login_throttle(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/admin/login', ['email' => $user->email, 'password' => 'salah']);
        }

        $this->post('/admin/login', ['email' => $user->email, 'password' => 'salah'])
            ->assertStatus(429);
    }

    public function test_registration_is_blocked_after_five_attempts_from_same_ip(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post(route('register.submit'), ['name' => 'X']);
        }

        $this->post(route('register.submit'), ['name' => 'X'])->assertStatus(429);
    }

    public function test_document_uploads_are_limited_per_user(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->actingAs($user)->post('/status-booking/TIDAK-ADA/upload-all')
                ->assertStatus(404);
        }

        $this->actingAs($user)->post('/status-booking/TIDAK-ADA/upload-all')
            ->assertStatus(429);
    }
}
