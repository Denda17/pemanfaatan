<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

/**
 * Berkas unggahan tidak boleh pernah dijalankan browser sebagai halaman web:
 * tipe disajikan dari deteksi isi di server, bukan dari klaim pengunggah.
 */
class UploadedFileServingSecurityTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

    private const POLYGLOT = "%PDF-1.4\n<html><body><script>alert(1)</script></body></html>\n";

    private User $applicant;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->applicant = User::factory()->create(['role' => 'peminat']);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'document_review',
            'tanggal_booking' => now(),
        ] + $this->identityFields());
    }

    private function storedDocument(string $content, string $claimedType, string $name = 'proposal.pdf'): BookingDocument
    {
        Storage::disk('local')->put('booking-documents/'.$name, $content);

        return BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_SURAT_PERMOHONAN')->firstOrFail()->id,
            'nomor_dokumen' => 'X/'.$this->booking->kode_booking,
            'tanggal_dokumen' => now(),
            'file_path' => 'booking-documents/'.$name,
            'file_name' => $name,
            'file_type' => $claimedType,
            'status_verifikasi' => 'pending',
        ]);
    }

    public function test_claimed_html_type_is_ignored_and_detected_type_is_served(): void
    {
        $document = $this->storedDocument(self::POLYGLOT, 'text/html');

        $response = $this->actingAs($this->applicant)->get(route('booking.documents.view', $document))->assertOk();

        $this->assertStringStartsWith('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', $response->headers->get('Cache-Control'));
    }

    public function test_file_whose_real_content_is_html_is_never_inline_or_html(): void
    {
        $document = $this->storedDocument('<html><script>alert(1)</script></html>', 'application/pdf', 'palsu.pdf');

        $response = $this->actingAs($this->applicant)->get(route('booking.documents.view', $document))->assertOk();

        $this->assertStringStartsWith('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
    }

    public function test_download_route_has_private_cache_headers(): void
    {
        $document = $this->storedDocument(self::POLYGLOT, 'text/html');

        $response = $this->actingAs($this->applicant)->get(route('booking.documents.download', $document))->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_file_name_with_quotes_and_line_breaks_cannot_break_the_header(): void
    {
        $document = $this->storedDocument(self::POLYGLOT, 'application/pdf');
        $document->update(['file_name' => "a\"b\r\nX-Injected: 1.pdf"]);

        $response = $this->actingAs($this->applicant)->get(route('booking.documents.view', $document))->assertOk();

        $this->assertNull($response->headers->get('X-Injected'));
        $this->assertStringNotContainsString("\n", $response->headers->get('Content-Disposition'));
    }

    public function test_upload_stores_detected_type_not_the_one_claimed_by_the_client(): void
    {
        $file = UploadedFile::fake()->createWithContent('proposal.pdf', self::POLYGLOT);

        $this->actingAs($this->applicant)
            ->post(route('booking.upload-dokumen', $this->booking->kode_booking), [
                'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_SURAT_PERMOHONAN')->firstOrFail()->id,
                'dokumen_file' => new UploadedFile($file->getPathname(), 'proposal.pdf', 'text/html', null, true),
            ]);

        $stored = BookingDocument::where('booking_id', $this->booking->id)->firstOrFail();
        $this->assertSame('application/pdf', $stored->file_type);
    }
}
