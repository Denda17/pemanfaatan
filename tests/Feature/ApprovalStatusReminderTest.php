<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\DocumentsRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Setelah Keputusan Gubernur terverifikasi tetapi status masih "Persetujuan Gubernur", admin diingatkan
 * mengubah status ke "Disetujui Gubernur" agar peminat dapat meminta kode billing.
 */
class ApprovalStatusReminderTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function bookingWithKepgub(string $status, string $verification = 'verified'): Booking
    {
        $booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => $status,
            'tanggal_booking' => now()->subDays(30),
        ]);

        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => now()->subDays(2)->toDateString(),
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => $verification,
        ]);

        return $booking->fresh();
    }

    private function editPage(Booking $booking): Testable
    {
        return Livewire::actingAs($this->admin)->test(EditBooking::class, ['record' => $booking->id]);
    }

    public function test_banner_asks_admin_to_change_status_when_kepgub_is_verified_but_status_is_governor_approval(): void
    {
        $booking = $this->bookingWithKepgub('governor_approval');

        $this->assertTrue($booking->awaitsApprovalStatusChange());
        $this->editPage($booking)->assertSee('LANGKAH BERIKUTNYA')->assertSee('Disetujui Gubernur');
    }

    public function test_no_banner_when_status_is_already_approved_or_kepgub_is_not_verified(): void
    {
        $approved = $this->bookingWithKepgub('approved');
        $this->assertFalse($approved->awaitsApprovalStatusChange());
        $this->editPage($approved)->assertDontSee('LANGKAH BERIKUTNYA');

        $unverified = $this->bookingWithKepgub('governor_approval', 'pending');
        $this->assertFalse($unverified->awaitsApprovalStatusChange());
        $this->editPage($unverified)->assertDontSee('LANGKAH BERIKUTNYA');
    }

    public function test_verifying_the_kepgub_document_reminds_admin_to_change_status(): void
    {
        $booking = $this->bookingWithKepgub('governor_approval', 'pending');
        $document = $booking->documents()->first();

        Livewire::actingAs($this->admin)
            ->test(DocumentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->set('activeTab', 'administrasi')
            ->callTableAction('verifikasi', $document)
            ->assertNotified('Langkah berikutnya: ubah status');
    }
}
