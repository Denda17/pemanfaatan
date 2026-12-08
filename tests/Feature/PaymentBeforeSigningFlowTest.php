<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentBeforeSigningFlowTest extends TestCase
{
    use DatabaseTransactions;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->applicant = User::factory()->create(['role' => 'peminat']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function requirement(string $kode): BookingRequirement
    {
        return BookingRequirement::where('kode', $kode)->firstOrFail();
    }

    private function document(Booking $booking, string $kode, string $status = 'verified', ?string $number = null, ?string $date = null): BookingDocument
    {
        return BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => $this->requirement($kode)->id,
            'nomor_dokumen' => $number,
            'tanggal_dokumen' => $date,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => $status,
        ]);
    }

    /**
     * Permohonan yang sampai tahap Disetujui Gubernur: berkas pemohon lengkap, Kepgub dan PKS terverifikasi.
     */
    private function approvedBooking(string $scheme): Booking
    {
        $booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => $scheme,
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(30),
        ]);

        foreach (['REQ_SURAT_PERMOHONAN', 'REQ_SURAT_PERNYATAAN', 'REQ_KTP', 'REQ_NPWP'] as $kode) {
            $this->document($booking, $kode);
        }
        $this->document($booking, 'REQ_PERJANJIAN_SEWA', 'verified', '045/PKS/2026', now()->toDateString());
        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'verified', '032/Kepgub/2026', now()->subDays(10)->toDateString());

        return $booking;
    }

    private function sign(Booking $booking): void
    {
        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'contract_signed'])
            ->call('save');
    }

    public function test_sekaligus_applicant_can_pay_while_approved_and_then_the_contract_can_be_signed(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $reqId = $this->requirement('REQ_BUKTI_BAYAR')->id;

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee(route('booking.upload-dokumen', $booking->kode_booking), false)
            ->assertSee('name="booking_requirement_id" value="'.$reqId.'"', false);

        $this->sign($booking);
        $this->assertSame('approved', $booking->fresh()->status, 'belum bayar');

        $this->actingAs($this->applicant)
            ->post(route('booking.upload-dokumen', $booking->kode_booking), [
                'booking_requirement_id' => $reqId,
                'dokumen_file' => UploadedFile::fake()->create('bukti-setor.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $proof = BookingDocument::where('booking_id', $booking->id)->where('booking_requirement_id', $reqId)->firstOrFail();
        $this->assertSame('pending', $proof->status_verifikasi);

        $this->sign($booking);
        $this->assertSame('approved', $booking->fresh()->status, 'bukti setor belum diverifikasi');

        $proof->update(['status_verifikasi' => 'verified']);
        $this->sign($booking);
        $this->assertSame('contract_signed', $booking->fresh()->status);
    }

    public function test_bertahap_applicant_pays_termin_one_via_the_payment_proof_slot_and_admin_settlement_unlocks_signing(): void
    {
        $booking = $this->approvedBooking('bertahap');
        $reqId = $this->requirement('REQ_BUKTI_BAYAR')->id;

        // Termin 1 diunggah lewat slot Bukti Bayar (tampilan menautkan Termin 1 ke slot ini).
        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee(route('booking.upload-dokumen', $booking->kode_booking), false)
            ->assertSee('name="booking_requirement_id" value="'.$reqId.'"', false);

        $this->actingAs($this->applicant)
            ->post(route('booking.upload-dokumen', $booking->kode_booking), [
                'booking_requirement_id' => $reqId,
                'dokumen_file' => UploadedFile::fake()->create('bukti-termin-1.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();
        $this->assertSame('pending_verifikasi', $payment->status_pembayaran);

        $this->sign($booking);
        $this->assertSame('approved', $booking->fresh()->status, 'termin 1 belum disahkan');

        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('verifikasi_lunas', $payment, data: ['nominal_disetor' => $payment->nominal_kewajiban]);

        $this->sign($booking);
        $this->assertSame('contract_signed', $booking->fresh()->status);
    }

    public function test_newest_kepgub_wins_over_an_older_lapsed_one(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $booking->documents()->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_KEPUTUSAN_GUBERNUR'))
            ->update(['tanggal_dokumen' => now()->subDays(150)->toDateString()]);
        $this->assertTrue($booking->fresh()->isSigningDeadlineLapsed());

        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'verified', '055/Kepgub/2027', now()->subDays(5)->toDateString());

        $this->assertSame('055/Kepgub/2027', $booking->fresh()->kepgubDocument()->nomor_dokumen);
        $this->assertFalse($booking->fresh()->isSigningDeadlineLapsed());
    }

    public function test_verified_kepgub_is_preferred_over_a_newer_pending_one(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'pending', '055/Kepgub/2027', now()->toDateString());

        $this->assertSame('032/Kepgub/2026', $booking->fresh()->kepgubDocument()->nomor_dokumen);
    }

    public function test_manual_booking_creation_cannot_start_in_an_advanced_status(): void
    {
        $this->assertSame(['pending', 'document_review'], array_keys(BookingResource::statusOptionsFor(null)));

        $asset = Asset::factory()->create(['status_ketersediaan' => 'tersedia']);

        Livewire::actingAs($this->admin())
            ->test(CreateBooking::class)
            ->fillForm([
                'asset_id' => $asset->id,
                'tipe_pemohon' => 'perorangan',
                'nama_pemohon' => 'Input Manual',
                'nomor_whatsapp' => '081234567890',
                'durasi_sewa_tahun' => 2,
                'skema_pembayaran' => 'sekaligus',
                'nilai_sewa_tahunan' => 60000000,
                'status' => 'contract_signed',
            ])
            ->call('create')
            ->assertNotified('Status Awal Tidak Diizinkan');

        $this->assertSame(0, Booking::where('asset_id', $asset->id)->count());
    }

    public function test_unverified_kepgub_dates_are_not_shown_to_the_applicant_before_approval(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $booking->update(['status' => 'governor_approval']);
        $booking->documents()->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_KEPUTUSAN_GUBERNUR'))
            ->update(['status_verifikasi' => 'pending']);

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertDontSee('Keputusan Gubernur ditandatangani')
            ->assertDontSee('Lunasi dan tandatangani PKS sebelum');
    }

    public function test_admin_sees_the_lapsed_deadline_notice_until_the_contract_is_signed(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $booking->documents()->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_KEPUTUSAN_GUBERNUR'))
            ->update(['tanggal_dokumen' => now()->subDays(150)->toDateString()]);

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->assertSee('BATAS 3 BULAN TERLAMPAUI');

        $booking->update(['status' => 'contract_signed']);

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->assertDontSee('BATAS 3 BULAN TERLAMPAUI');
    }
}
