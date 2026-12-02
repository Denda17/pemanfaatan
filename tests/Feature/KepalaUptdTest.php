<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class KepalaUptdTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function rejectedBooking(): Booking
    {
        Notification::fake();

        return Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'tersedia'])->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'uji.'.uniqid().'@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'rejected',
            'tanggal_booking' => now(),
        ]);
    }

    public function test_only_one_kepala_exists_and_handover_moves_the_role(): void
    {
        User::where('is_kepala_uptd', true)->update(['is_kepala_uptd' => false]);
        $first = $this->admin();
        $second = $this->admin();

        $first->makeKepalaUptd();
        $second->makeKepalaUptd();

        $this->assertFalse($first->fresh()->isKepalaUptd());
        $this->assertTrue($second->fresh()->isKepalaUptd());
        $this->assertSame(1, User::where('is_kepala_uptd', true)->count());
    }

    public function test_regular_admin_cannot_restore_and_does_not_see_the_action(): void
    {
        $booking = $this->rejectedBooking();
        $admin = $this->admin();

        try {
            $booking->restoreFromRejection($admin, 'Mencoba memulihkan tanpa wewenang.');
            $this->fail('Seharusnya ditolak.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Kepala UPTD', $e->getMessage());
        }

        $this->assertSame('rejected', $booking->fresh()->status);

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $booking->id])
            ->assertActionHidden('pulihkan_permohonan');
    }

    public function test_kepala_sees_and_can_use_the_restore_action(): void
    {
        $booking = $this->rejectedBooking();
        $kepala = $this->admin();
        $kepala->makeKepalaUptd();

        Livewire::actingAs($kepala->fresh())->test(EditBooking::class, ['record' => $booking->id])
            ->assertActionVisible('pulihkan_permohonan')
            ->callAction('pulihkan_permohonan', ['alasan_pemulihan' => 'Penolakan keliru, berkas lengkap.']);

        $this->assertSame('document_review', $booking->fresh()->status);
    }

    public function test_inactive_kepala_loses_authority(): void
    {
        $kepala = $this->admin();
        $kepala->makeKepalaUptd();
        $kepala->forceFill(['is_active' => false])->save();

        $this->assertFalse($kepala->fresh()->isKepalaUptd());
    }

    public function test_kepala_cannot_be_deleted_or_edited_by_other_admins(): void
    {
        $kepala = $this->admin();
        $kepala->makeKepalaUptd();
        $other = $this->admin();

        $this->assertFalse($other->can('delete', $kepala->fresh()));

        $this->actingAs($other);
        $this->assertTrue(UserResource::isRoleLocked($kepala->fresh()));
        $this->assertFalse(UserResource::isRoleLocked($this->admin()));
    }

    public function test_only_kepala_can_hand_over_the_role_from_the_user_list(): void
    {
        $kepala = $this->admin();
        $kepala->makeKepalaUptd();
        $target = $this->admin();
        $regular = $this->admin();

        Livewire::actingAs($regular)->test(ListUsers::class)
            ->assertTableActionHidden('jadikan_kepala', $target);

        Livewire::actingAs($kepala->fresh())->test(ListUsers::class)
            ->assertTableActionVisible('jadikan_kepala', $target)
            ->callTableAction('jadikan_kepala', $target);

        $this->assertTrue($target->fresh()->isKepalaUptd());
        $this->assertFalse($kepala->fresh()->isKepalaUptd());
    }

    public function test_cli_commands_set_kepala_for_active_admins_only(): void
    {
        $admin = $this->admin();
        $applicant = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        $this->artisan('user:set-kepala', ['email' => $applicant->email])->assertFailed();
        $this->assertFalse($applicant->fresh()->is_kepala_uptd);

        $this->artisan('user:set-kepala', ['email' => $admin->email])->assertSuccessful();
        $this->assertTrue($admin->fresh()->isKepalaUptd());

        $email = 'kepala.baru.'.uniqid().'@example.test';
        $this->artisan('user:create-admin', ['email' => $email, '--password' => 'SandiKuat12345', '--kepala' => true])->assertSuccessful();
        $this->assertTrue(User::where('email', $email)->firstOrFail()->isKepalaUptd());
        $this->assertFalse($admin->fresh()->isKepalaUptd());
    }

    public function test_registration_and_mass_assignment_cannot_grant_kepala(): void
    {
        $user = User::create([
            'name' => 'X',
            'email' => 'x.'.uniqid().'@example.test',
            'password' => 'SandiKuat12345',
            'role' => 'peminat',
            'is_kepala_uptd' => true,
        ]);

        $this->assertFalse((bool) $user->fresh()->is_kepala_uptd);
    }
}
