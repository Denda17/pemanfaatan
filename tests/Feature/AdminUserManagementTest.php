<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use DatabaseTransactions;

    public function test_create_admin_command_creates_active_admin_with_hashed_password(): void
    {
        $email = 'admin.baru.'.uniqid().'@example.test';

        $this->artisan('user:create-admin', ['email' => $email, '--name' => 'Admin Baru', '--password' => 'SandiKuat12345'])
            ->assertSuccessful();

        $admin = User::where('email', $email)->firstOrFail();

        $this->assertSame('admin', $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertNotSame('SandiKuat12345', $admin->password);
        $this->assertTrue($admin->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_create_admin_command_rejects_short_password_and_duplicate_email(): void
    {
        $email = 'dup.'.uniqid().'@example.test';

        $this->artisan('user:create-admin', ['email' => $email, '--password' => 'pendek'])->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => $email]);

        User::factory()->create(['email' => $email]);
        $this->artisan('user:create-admin', ['email' => $email, '--password' => 'SandiKuat12345'])->assertFailed();
    }

    public function test_create_admin_command_generates_password_when_none_given(): void
    {
        $email = 'acak.'.uniqid().'@example.test';

        $this->artisan('user:create-admin', ['email' => $email])->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => $email, 'role' => 'admin']);
    }

    public function test_applicant_cannot_manage_users_but_admin_can(): void
    {
        $applicant = User::factory()->create(['role' => 'peminat', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->assertFalse($applicant->can('viewAny', User::class));
        $this->assertFalse($applicant->can('create', User::class));
        $this->assertTrue($admin->can('viewAny', User::class));
        $this->assertTrue($admin->can('create', User::class));
    }

    public function test_admin_cannot_delete_self_but_can_delete_applicant(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $applicant = User::factory()->create(['role' => 'peminat']);

        $this->assertFalse($admin->can('delete', $admin));
        $this->assertTrue($admin->can('delete', $applicant));
    }
}
