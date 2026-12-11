<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class BookingStatusTransitionTest extends TestCase
{
    use DatabaseTransactions;

    private function makeBooking(string $status): Booking
    {
        Notification::fake();

        $asset = Asset::factory()->create(['status_ketersediaan' => 'proses_booking']);

        return Booking::create([
            'asset_id' => $asset->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'nik' => '3273010101900001',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    public function test_status_options_only_include_current_and_allowed_targets(): void
    {
        $options = BookingResource::statusOptionsFor($this->makeBooking('pending'));

        $this->assertSame(['pending', 'document_review', 'rejected', 'expired'], array_keys($options));
        $this->assertArrayNotHasKey('approved', $options);
        $this->assertArrayNotHasKey('contract_signed', $options);
    }

    public function test_admin_cannot_skip_from_pending_to_approved(): void
    {
        $booking = $this->makeBooking('pending');

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'approved'])
            ->call('save')
            ->assertNotified('Perpindahan Status Tidak Diizinkan');

        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_admin_can_follow_the_allowed_path(): void
    {
        $booking = $this->makeBooking('pending');

        foreach (['document_review', 'field_survey', 'negotiation', 'governor_approval'] as $next) {
            // Jendela pengajuan bukan fokus tes ini (gerbangnya diuji di BookingWindowGateTest).
            Asset::whereKey($booking->asset_id)->update(['booking_deadline_at' => null]);

            Livewire::actingAs($this->admin())
                ->test(EditBooking::class, ['record' => $booking->id])
                ->fillForm(['status' => $next])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($next, $booking->fresh()->status);
        }
    }

    public function test_terminal_statuses_cannot_be_reopened_by_admin(): void
    {
        foreach (['rejected', 'expired', 'contract_signed'] as $terminal) {
            $booking = $this->makeBooking($terminal);

            $this->assertSame([], $booking->allowedAdminStatusTargets());

            Livewire::actingAs($this->admin())
                ->test(EditBooking::class, ['record' => $booking->id])
                ->fillForm(['status' => 'pending'])
                ->call('save')
                ->assertNotified('Perpindahan Status Tidak Diizinkan');

            $this->assertSame($terminal, $booking->fresh()->status);
        }
    }

    public function test_beauty_contest_status_cannot_be_moved_forward_manually(): void
    {
        $booking = $this->makeBooking('beauty_contest');

        $this->assertFalse($booking->canAdminTransitionTo('approved'));
        $this->assertFalse($booking->canAdminTransitionTo('document_review'));
        $this->assertTrue($booking->canAdminTransitionTo('rejected'));
    }

    public function test_system_paths_are_unaffected_by_admin_rules(): void
    {
        $booking = $this->makeBooking('beauty_contest');

        $booking->awardBeautyContestWinner(null, 'uji');

        $this->assertSame('document_review', $booking->fresh()->status);
    }
}
