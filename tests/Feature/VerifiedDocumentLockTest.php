<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class VerifiedDocumentLockTest extends TestCase
{
    use DatabaseTransactions;

    private User $applicant;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');

        $this->applicant = User::factory()->create(['role' => 'peminat']);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking', 'booking_deadline_at' => now()->addDays(3)])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'uji.'.uniqid().'@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'bertahap',
            'status' => 'document_review',
            'tanggal_booking' => now(),
        ]);
    }

    private function requirement(string $kode): BookingRequirement
    {
        return BookingRequirement::where('kode', $kode)->firstOrFail();
    }

    private function document(string $kode, string $status): BookingDocument
    {
        return BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => $this->requirement($kode)->id,
            'nomor_dokumen' => $kode.'/X',
            'tanggal_dokumen' => now(),
            'file_path' => 'booking-documents/lama.pdf',
            'file_name' => 'lama.pdf',
            'file_size' => 100,
            'file_type' => 'application/pdf',
            'status_verifikasi' => $status,
        ]);
    }

    private function upload(string $kode): TestResponse
    {
        return $this->actingAs($this->applicant)->post(route('booking.upload-dokumen', $this->booking->kode_booking), [
            'booking_requirement_id' => $this->requirement($kode)->id,
            'dokumen_file' => UploadedFile::fake()->create('baru.pdf', 50, 'application/pdf'),
        ]);
    }

    public function test_verified_document_cannot_be_overwritten_and_no_file_is_left_behind(): void
    {
        $doc = $this->document('REQ_NIB', 'verified');

        $this->upload('REQ_NIB')->assertSessionHas('error');

        $doc->refresh();
        $this->assertSame('verified', $doc->status_verifikasi);
        $this->assertSame('booking-documents/lama.pdf', $doc->file_path);
        $this->assertSame([], Storage::disk('local')->allFiles('booking-documents'));
    }

    public function test_pending_and_revision_documents_can_still_be_replaced(): void
    {
        foreach (['pending', 'revision'] as $status) {
            $doc = $this->document('REQ_NIB', $status);

            $this->upload('REQ_NIB')->assertSessionHas('success');

            $doc->refresh();
            $this->assertSame('pending', $doc->status_verifikasi);
            $this->assertNotSame('booking-documents/lama.pdf', $doc->file_path);
            $doc->delete();
        }
    }

    public function test_other_requirements_are_unaffected_by_a_verified_one(): void
    {
        $this->document('REQ_NIB', 'verified');

        $this->upload('REQ_NPWP')->assertSessionHas('success');

        $this->assertDatabaseHas('booking_documents', [
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => $this->requirement('REQ_NPWP')->id,
            'status_verifikasi' => 'pending',
        ]);
    }

    public function test_paid_termin_one_blocks_payment_proof_upload_via_document_route(): void
    {
        BookingPayment::create([
            'booking_id' => $this->booking->id,
            'termin_ke' => 1,
            'tahun_ke' => 'Tahun ke-1',
            'status_pembayaran' => 'lunas',
        ]);

        $this->upload('REQ_BUKTI_BAYAR')->assertSessionHas('error');

        $this->assertSame('lunas', BookingPayment::where('booking_id', $this->booking->id)->where('termin_ke', 1)->value('status_pembayaran'));
    }

    public function test_verified_payment_proof_document_blocks_termin_one_upload_route(): void
    {
        $doc = $this->document('REQ_BUKTI_BAYAR', 'verified');

        $this->actingAs($this->applicant)->post(route('booking.upload-termin', $this->booking->kode_booking), [
            'termin_ke' => 1,
            'bukti_file' => UploadedFile::fake()->create('bukti.pdf', 50, 'application/pdf'),
        ])->assertSessionHas('error');

        $this->assertSame('verified', $doc->fresh()->status_verifikasi);
        $this->assertSame('booking-documents/lama.pdf', $doc->fresh()->file_path);
    }
}
