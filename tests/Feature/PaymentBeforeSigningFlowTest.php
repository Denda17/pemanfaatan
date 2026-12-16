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
use App\Notifications\PaymentStatusChangedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\ProvidesSkpdData;
use Tests\TestCase;

class PaymentBeforeSigningFlowTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesSkpdData;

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
            'tanggal_perjanjian' => $kode === 'REQ_PERJANJIAN_SEWA' ? $date : null,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => $status,
        ]);
    }

    /**
     * Permohonan yang sampai tahap Disetujui Gubernur: berkas pemohon lengkap dan Kepgub terverifikasi (PKS belum ada).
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

    private function requestCode(Booking $booking, int $termin = 1): TestResponse
    {
        return $this->actingAs($this->applicant)
            ->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => $termin]);
    }

    private function uploadProof(Booking $booking, int $termin = 1): TestResponse
    {
        return $this->actingAs($this->applicant)->post(route('booking.upload-termin', $booking->kode_booking), [
            'termin_ke' => $termin,
            'bukti_file' => UploadedFile::fake()->create('bukti-setor.pdf', 100, 'application/pdf'),
        ]);
    }

    private function issueCode(Booking $booking, int $termin = 1): BookingPayment
    {
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', $termin)->firstOrFail();

        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('terbitkan_kode_bayar', $payment, data: [
                'kode_pembayaran' => 'BILL-0001',
                'nomor_surat' => '900/123/UPTD',
                'tanggal_surat' => '2026-12-09',
                'kode_bayar_file_path' => UploadedFile::fake()->create('surat-pemberitahuan.pdf', 50, 'application/pdf'),
            ])
            ->assertHasNoTableActionErrors();

        return $payment->fresh();
    }

    private function settle(Booking $booking, BookingPayment $payment): void
    {
        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => $payment->nominal_kewajiban]);
    }

    private function addPks(Booking $booking): BookingDocument
    {
        return $this->document($booking, 'REQ_PERJANJIAN_SEWA', 'verified', '045/PKS/2026', now()->toDateString());
    }

    public function test_sekaligus_full_flow_goes_through_billing_code_proof_settlement_pks_and_signing(): void
    {
        $booking = $this->approvedBooking('sekaligus');

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('Minta Kode Billing')
            ->assertSee('Nominal yang harus disetor: Rp 120.000.000')
            ->assertDontSee('Kirim Bukti Setor');

        $this->requestCode($booking)->assertSessionHasNoErrors()->assertSessionHas('success');
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();
        $this->assertSame('kode_diminta', $payment->status_pembayaran);
        $this->assertEquals(120000000, $payment->nominal_kewajiban);

        $this->uploadProof($booking)->assertSessionHas('error');
        $this->assertNull($payment->fresh()->file_path);

        $payment = $this->issueCode($booking);
        $this->assertSame('kode_terbit', $payment->status_pembayaran);
        $this->assertNotNull($payment->kode_bayar_file_path);

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('BILL-0001')
            ->assertSee('Lihat / Unduh Surat Pemberitahuan Pembayaran')
            ->assertSee('Kirim Bukti Setor');

        $this->uploadProof($booking)->assertSessionHasNoErrors()->assertSessionHas('success');
        $payment = $payment->fresh();
        $this->assertSame('pending_verifikasi', $payment->status_pembayaran);
        $this->assertFalse($booking->fresh()->isFirstPaymentSettled());

        // PKS belum boleh dicatat sebelum lunas, jadi gerbang kedua belum bisa diuji dengan PKS; status tetap tertahan.
        $this->sign($booking);
        $this->assertSame('approved', $booking->fresh()->status);

        $this->settle($booking, $payment);
        $this->assertTrue($booking->fresh()->isFirstPaymentSettled());
        $this->assertEquals(120000000, $booking->fresh()->nominal_disetor_pertama);

        $this->addPks($booking);
        $this->sign($booking);
        $this->assertSame('contract_signed', $booking->fresh()->status);
    }

    public function test_bertahap_termin_one_goes_through_the_same_billing_code_flow(): void
    {
        $booking = $this->approvedBooking('bertahap');

        $this->requestCode($booking)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->uploadProof($booking)->assertSessionHas('error');

        $payment = $this->issueCode($booking);
        $this->assertEquals(72000000, $payment->nominal_kewajiban);

        $this->uploadProof($booking)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->sign($booking);
        $this->assertSame('approved', $booking->fresh()->status, 'termin 1 belum disahkan');

        $this->settle($booking, $payment->fresh());
        $this->addPks($booking);
        $this->sign($booking);
        $this->assertSame('contract_signed', $booking->fresh()->status);
    }

    public function test_admin_can_reject_a_payment_proof_with_a_note_and_the_applicant_can_resubmit(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $this->requestCode($booking);
        $payment = $this->issueCode($booking);
        $this->uploadProof($booking)->assertSessionHasNoErrors();
        $payment = $payment->fresh();

        $manager = fn () => Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class]);

        $manager()->callTableAction('tolak_bukti', $payment, data: ['catatan' => ''])->assertHasTableActionErrors(['catatan' => 'required']);
        $this->assertSame('pending_verifikasi', $payment->fresh()->status_pembayaran);

        $manager()->callTableAction('tolak_bukti', $payment, data: ['catatan' => 'Bukti setor tidak terbaca, unggah ulang.'])->assertHasNoTableActionErrors();

        $payment = $payment->fresh();
        $this->assertSame('ditolak', $payment->status_pembayaran);
        $this->assertSame('Bukti setor tidak terbaca, unggah ulang.', $payment->catatan);
        $this->assertFalse($booking->fresh()->isFirstPaymentSettled());

        $manager()->assertTableActionHidden('verifikasi_lunas', $payment)->assertTableActionHidden('tolak_bukti', $payment);

        $mail = (new PaymentStatusChangedNotification($payment))->toMail($booking);
        $this->assertContains('Catatan petugas: Bukti setor tidak terbaca, unggah ulang.', $mail->introLines);

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('Perlu Perbaikan / Ditolak')
            ->assertSee('Bukti setor tidak terbaca, unggah ulang.')
            ->assertSee('Unggah Ulang Bukti Setor');

        $this->uploadProof($booking)->assertSessionHasNoErrors()->assertSessionHas('success');
        $payment = $payment->fresh();
        $this->assertSame('pending_verifikasi', $payment->status_pembayaran);
        $this->assertNull($payment->catatan);

        $manager()->assertTableActionVisible('verifikasi_lunas', $payment)->assertTableActionVisible('tolak_bukti', $payment);
    }

    public function test_termin_one_billing_code_cannot_be_requested_before_the_kepgub_is_approved(): void
    {
        foreach (['sekaligus', 'bertahap'] as $scheme) {
            foreach (['pending', 'document_review', 'field_survey', 'governor_approval'] as $status) {
                $booking = $this->approvedBooking($scheme);
                $booking->update(['status' => $status]);

                $this->requestCode($booking)->assertForbidden();
                $this->assertSame(0, $booking->payments()->count(), "{$scheme}/{$status}");
            }
        }
    }

    public function test_sekaligus_allows_only_one_payment_slot(): void
    {
        $booking = $this->approvedBooking('sekaligus');

        $this->requestCode($booking, 2)->assertSessionHasErrors('termin_ke');
        $this->assertSame(0, $booking->payments()->count());
    }

    public function test_payment_proof_cannot_be_uploaded_before_the_billing_code_is_issued_for_both_schemes(): void
    {
        foreach (['sekaligus', 'bertahap'] as $scheme) {
            $booking = $this->approvedBooking($scheme);

            // Tanpa permintaan sama sekali.
            $this->uploadProof($booking)->assertSessionHas('error');
            $this->assertSame(0, $booking->payments()->count(), $scheme);

            // Sudah meminta kode, tetapi belum diterbitkan admin.
            $this->requestCode($booking)->assertSessionHasNoErrors();
            $this->uploadProof($booking)->assertSessionHas('error');
            $this->assertNull($booking->payments()->first()->file_path, $scheme);
        }
    }

    public function test_the_first_billing_code_requires_the_letter_number_and_date(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $this->requestCode($booking);
        $payment = BookingPayment::where('booking_id', $booking->id)->firstOrFail();

        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('terbitkan_kode_bayar', $payment, data: [
                'kode_pembayaran' => 'BILL-0001',
                'kode_bayar_file_path' => UploadedFile::fake()->create('surat.pdf', 50, 'application/pdf'),
            ])
            ->assertHasTableActionErrors(['nomor_surat' => 'required', 'tanggal_surat' => 'required']);

        $this->assertSame('kode_diminta', $payment->fresh()->status_pembayaran);
    }

    public function test_letter_number_and_date_are_saved_and_shown_to_the_applicant(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $this->requestCode($booking);
        $payment = BookingPayment::where('booking_id', $booking->id)->firstOrFail();

        $issued = $this->issueCode($booking);

        $this->assertSame('900/123/UPTD', $issued->nomor_surat);
        $this->assertSame('2026-12-09', $issued->tanggal_surat->toDateString());

        $this->actingAs($booking->user)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('Surat Pemberitahuan Pembayaran No. 900/123/UPTD tanggal 09 Desember 2026');
    }

    public function test_the_first_billing_code_requires_the_payment_notice_letter(): void
    {
        $booking = $this->approvedBooking('sekaligus');
        $this->requestCode($booking);
        $payment = BookingPayment::where('booking_id', $booking->id)->firstOrFail();

        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('terbitkan_kode_bayar', $payment, data: ['kode_pembayaran' => 'BILL-0001', 'nomor_surat' => '1/A', 'tanggal_surat' => '2026-12-09'])
            ->assertHasTableActionErrors(['kode_bayar_file_path' => 'required']);

        $this->assertSame('kode_diminta', $payment->fresh()->status_pembayaran);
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
