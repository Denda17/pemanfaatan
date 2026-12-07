<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pengajuan yang sudah ditolak/gugur tidak boleh lagi muncul di antrean kerja admin,
 * meski masih menyimpan berkas atau pembayaran berstatus pending.
 */
class ClosedBookingQueueTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function bookingWith(string $status): Booking
    {
        $booking = Booking::createWithUniqueCode([
            'asset_id' => Asset::factory()->create()->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Antrean',
            'email' => 'antrean@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'bertahap',
            'status' => $status,
            'tanggal_booking' => now(),
        ]);

        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::firstOrFail()->id,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'pending',
        ]);

        BookingPayment::create([
            'booking_id' => $booking->id,
            'termin_ke' => 1,
            'tahun_ke' => 'Tahun ke-1',
            'status_pembayaran' => 'kode_diminta',
            'kode_diminta_at' => now(),
        ]);

        return $booking;
    }

    public function test_a_rejected_booking_with_pending_documents_is_not_in_the_verification_or_payment_tabs(): void
    {
        $open = $this->bookingWith('document_review');
        $rejected = $this->bookingWith('rejected');

        foreach (['perlu_verifikasi', 'minta_kode_bayar'] as $tab) {
            Livewire::actingAs($this->admin)
                ->test(ListBookings::class)
                ->set('activeTab', $tab)
                ->assertCanSeeTableRecords([$open])
                ->assertCanNotSeeTableRecords([$rejected]);
        }

        Livewire::actingAs($this->admin)
            ->test(ListBookings::class)
            ->set('activeTab', 'arsip')
            ->assertCanSeeTableRecords([$rejected]);
    }

    public function test_closing_a_booking_removes_it_from_the_navigation_badge(): void
    {
        $baseline = (int) (BookingResource::getNavigationBadge() ?? 0);

        $booking = $this->bookingWith('document_review');
        $this->assertSame($baseline + 1, (int) BookingResource::getNavigationBadge());

        $booking->update(['status' => 'rejected']);
        $this->assertSame($baseline, (int) (BookingResource::getNavigationBadge() ?? 0));
    }

    public function test_rejecting_a_booking_marks_its_pending_documents_as_not_processed_but_keeps_reviewed_ones(): void
    {
        $booking = $this->bookingWith('document_review');
        $reviewed = BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::orderByDesc('id')->firstOrFail()->id,
            'file_path' => 'booking-documents/y.pdf',
            'file_name' => 'y.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);

        $booking->update(['status' => 'rejected']);

        $this->assertSame(0, $booking->documents()->where('status_verifikasi', 'pending')->count());
        $this->assertSame(1, $booking->documents()->where('status_verifikasi', 'not_processed')->count());
        $this->assertSame('verified', $reviewed->fresh()->status_verifikasi);
    }
}
