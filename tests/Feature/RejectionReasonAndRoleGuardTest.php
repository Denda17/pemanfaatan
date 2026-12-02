<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class RejectionReasonAndRoleGuardTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function pendingBooking(): Booking
    {
        Notification::fake();

        return Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'uji.'.uniqid().'@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);
    }

    public function test_rejecting_from_the_edit_form_requires_a_reason(): void
    {
        $booking = $this->pendingBooking();

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'rejected', 'alasan_penolakan' => ''])
            ->call('save')
            ->assertHasFormErrors(['alasan_penolakan' => 'required']);

        $this->assertSame('pending', $booking->fresh()->status);

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'rejected', 'alasan_penolakan' => 'Lokasi tidak sesuai peruntukan.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('rejected', $booking->fresh()->status);
        $this->assertSame('Lokasi tidak sesuai peruntukan.', $booking->fresh()->alasan_penolakan);
    }

    public function test_rejecting_from_the_status_action_requires_a_reason_and_stores_it(): void
    {
        $booking = $this->pendingBooking();

        Livewire::actingAs($this->admin())
            ->test(ListBookings::class)
            ->callTableAction('update_status', $booking, ['status' => 'rejected', 'alasan_penolakan' => ''])
            ->assertHasTableActionErrors(['alasan_penolakan' => 'required']);

        $this->assertSame('pending', $booking->fresh()->status);

        Livewire::actingAs($this->admin())
            ->test(ListBookings::class)
            ->callTableAction('update_status', $booking, ['status' => 'rejected', 'alasan_penolakan' => 'Dokumen tidak memenuhi syarat.'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('rejected', $booking->fresh()->status);
        $this->assertSame('Dokumen tidak memenuhi syarat.', $booking->fresh()->alasan_penolakan);
    }

    public function test_non_rejecting_status_change_does_not_require_a_reason(): void
    {
        $booking = $this->pendingBooking();

        Livewire::actingAs($this->admin())
            ->test(ListBookings::class)
            ->callTableAction('update_status', $booking, ['status' => 'document_review'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('document_review', $booking->fresh()->status);
    }

    public function test_role_is_not_mass_assignable(): void
    {
        $user = User::create([
            'name' => 'X',
            'email' => 'x.'.uniqid().'@example.test',
            'password' => 'SandiKuat12345',
            'role' => 'admin',
        ]);

        $this->assertSame('peminat', $user->fresh()->role);
    }

    public function test_public_registration_always_creates_an_applicant(): void
    {
        $email = 'daftar.'.uniqid().'@example.test';

        $this->post(route('register.submit'), [
            'name' => 'Pendaftar',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'phone' => '081200000000',
            'agree' => '1',
            'role' => 'admin',
        ]);

        $this->assertSame('peminat', User::where('email', $email)->firstOrFail()->role);
    }

    public function test_admin_panel_can_still_set_role_when_creating_and_editing_users(): void
    {
        $email = 'petugas.baru.'.uniqid().'@example.test';

        Livewire::actingAs($this->admin())
            ->test(CreateUser::class)
            ->fillForm([
                'name' => 'Petugas Baru',
                'email' => $email,
                'password' => 'SandiKuat12345',
                'phone' => '081200000001',
                'role' => 'admin',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::where('email', $email)->firstOrFail();
        $this->assertSame('admin', $created->role);

        Livewire::actingAs($this->admin())
            ->test(EditUser::class, ['record' => $created->id])
            ->fillForm(['role' => 'peminat'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('peminat', $created->fresh()->role);
    }
}
