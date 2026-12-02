<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PanelAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_applicant_with_staff_email_domain_cannot_open_admin_panel(): void
    {
        $applicant = User::factory()->create([
            'email' => 'penyusup.'.uniqid().'@pemanfaatan.jabarprov.go.id',
            'role' => 'peminat',
            'is_active' => true,
        ]);

        $this->actingAs($applicant)->get('/admin')->assertForbidden();
        $this->actingAs($applicant)->get('/admin/bookings')->assertForbidden();
        $this->actingAs($applicant)->get('/admin/users')->assertForbidden();
    }

    public function test_public_registration_with_staff_email_domain_does_not_grant_panel_access(): void
    {
        $email = 'daftar.'.uniqid().'@pemanfaatan.jabarprov.go.id';

        $this->post(route('register.submit'), [
            'name' => 'Pendaftar Baru',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'phone' => '081200000000',
            'agree' => '1',
        ]);

        $registered = User::where('email', $email)->firstOrFail();

        $this->actingAs($registered)->get('/admin')->assertForbidden();
    }

    public function test_active_admin_can_open_admin_panel(): void
    {
        $admin = User::factory()->create([
            'email' => 'petugas.'.uniqid().'@example.test',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_inactive_admin_cannot_open_admin_panel(): void
    {
        $admin = User::factory()->create([
            'email' => 'nonaktif.'.uniqid().'@example.test',
            'role' => 'admin',
            'is_active' => false,
        ]);

        $this->actingAs($admin)->get('/admin')->assertForbidden();
    }
}
