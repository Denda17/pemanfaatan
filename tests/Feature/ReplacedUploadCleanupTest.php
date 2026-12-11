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
use Tests\TestCase;

/**
 * Unggah ulang berkas tidak boleh meninggalkan berkas lama yatim di storage privat,
 * namun berkas yang masih dirujuk baris lain harus tetap ada.
 */
class ReplacedUploadCleanupTest extends TestCase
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

    private function booking(string $scheme = 'sekaligus'): Booking
    {
        return Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking', 'booking_deadline_at' => now()->addDays(3)])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => $scheme,
            'nilai_sewa_tahunan' => 60000000,
            'rencana_peruntukan' => 'Usaha kuliner',
            'status' => 'document_review',
            'tanggal_booking' => now(),
        ]);
    }

    private function requirementId(string $kode): int
    {
        return BookingRequirement::where('kode', $kode)->firstOrFail()->id;
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 50, 'application/pdf');
    }

    private function uploadDocument(Booking $booking, string $kode, string $name): void
    {
        $this->actingAs($this->applicant)
            ->post(route('booking.upload-dokumen', $booking->kode_booking), [
                'booking_requirement_id' => $this->requirementId($kode),
                'dokumen_file' => $this->pdf($name),
            ])->assertSessionHasNoErrors();
    }

    public function test_replacing_a_document_deletes_the_previous_file_and_keeps_the_new_one(): void
    {
        $booking = $this->booking();

        $this->uploadDocument($booking, 'REQ_KTP', 'ktp-lama.pdf');
        $oldPath = BookingDocument::where('booking_id', $booking->id)->firstOrFail()->file_path;
        Storage::disk('local')->assertExists($oldPath);

        $this->uploadDocument($booking, 'REQ_KTP', 'ktp-baru.pdf');
        $newPath = BookingDocument::where('booking_id', $booking->id)->firstOrFail()->file_path;

        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($newPath);
        $this->assertSame(1, BookingDocument::where('booking_id', $booking->id)->count());
    }

    /**
     * Permohonan Disetujui Gubernur dengan kode billing termin 1 yang sudah diterbitkan admin.
     */
    private function bookingWithIssuedCode(string $scheme): Booking
    {
        $booking = $this->booking($scheme);
        // Jendela pengajuan dianggap sudah selesai (tanpa batas) agar lompatan status langsung ke tahap lanjut tidak terkena gerbang jendela.
        $booking->asset->update(['booking_deadline_at' => null]);
        $booking->update(['status' => 'approved']);
        BookingPayment::create([
            'booking_id' => $booking->id,
            'termin_ke' => 1,
            'tahun_ke' => 'Tahun ke-1',
            'kode_pembayaran' => 'BILL-0001',
            'status_pembayaran' => 'kode_terbit',
        ]);

        return $booking;
    }

    public function test_replacing_the_first_payment_proof_removes_the_old_file_for_both_schemes(): void
    {
        foreach (['sekaligus', 'bertahap'] as $scheme) {
            $booking = $this->bookingWithIssuedCode($scheme);

            foreach (['setor-lama.pdf', 'setor-baru.pdf'] as $name) {
                $this->actingAs($this->applicant)
                    ->post(route('booking.upload-termin', $booking->kode_booking), [
                        'termin_ke' => 1,
                        'bukti_file' => $this->pdf($name),
                    ])->assertSessionHasNoErrors();

                $paths[$name] = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail()->file_path;
            }

            $this->assertNotSame($paths['setor-lama.pdf'], $paths['setor-baru.pdf']);
            Storage::disk('local')->assertMissing($paths['setor-lama.pdf']);
            Storage::disk('local')->assertExists($paths['setor-baru.pdf']);
        }
    }

    public function test_a_file_still_referenced_by_another_record_is_kept(): void
    {
        $booking = $this->booking();
        $this->uploadDocument($booking, 'REQ_KTP', 'ktp-lama.pdf');
        $sharedPath = BookingDocument::where('booking_id', $booking->id)->firstOrFail()->file_path;

        $other = $this->booking();
        BookingDocument::create([
            'booking_id' => $other->id,
            'booking_requirement_id' => $this->requirementId('REQ_KTP'),
            'file_path' => $sharedPath,
            'file_name' => 'dipakai-bersama.pdf',
            'file_size' => 50,
            'status_verifikasi' => 'pending',
        ]);

        $this->uploadDocument($booking, 'REQ_KTP', 'ktp-baru.pdf');

        Storage::disk('local')->assertExists($sharedPath);
    }
}
