<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Notifications\ApplicantDocumentsSubmittedAdminNotification;
use App\Notifications\BookingStatusChangedNotification;
use App\Notifications\PaymentStatusChangedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Email status memuat keadaan saat kejadian (bukan saat antrean mengirim), dan petugas diberi tahu
 * ketika pemohon melengkapi atau memperbaiki berkas.
 */
class EventTimeNotificationTest extends TestCase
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

    private function booking(string $status = 'pending'): Booking
    {
        return Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking', 'booking_deadline_at' => now()->addDays(3)])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'rencana_peruntukan' => 'Usaha kuliner',
            'status' => $status,
            'tanggal_booking' => now(),
        ]);
    }

    /**
     * Hapus batas jendela pengajuan objek (jendela bukan fokus tes ini; gerbangnya diuji di BookingWindowGateTest).
     */
    private function closeSubmissionWindow(Booking $booking): void
    {
        Asset::whereKey($booking->asset_id)->update(['booking_deadline_at' => null]);
        $booking->unsetRelation('asset');
    }

    /**
     * Kumpulkan notifikasi on-demand yang terkirim dan perlakukan seperti antrean: serialisasi lalu muat ulang.
     *
     * @return array<int, object>
     */
    private function queuedOnDemand(string $class): array
    {
        $collected = [];
        Notification::assertSentOnDemand($class, function ($notification) use (&$collected): bool {
            $collected[] = unserialize(serialize($notification));

            return true;
        });

        return $collected;
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 50, 'application/pdf');
    }

    private function requirementId(string $kode): int
    {
        return BookingRequirement::where('kode', $kode)->firstOrFail()->id;
    }

    public function test_status_emails_keep_the_status_of_each_event_even_when_rendered_later(): void
    {
        $booking = $this->booking('pending');
        $booking->update(['status' => 'document_review']);
        $this->closeSubmissionWindow($booking);
        $booking->update(['status' => 'field_survey']);
        $booking->update(['status' => 'rejected', 'alasan_penolakan' => 'Lokasi tidak sesuai.']);

        $subjects = collect($this->queuedOnDemand(BookingStatusChangedNotification::class))
            ->map(fn (BookingStatusChangedNotification $n): string => $n->toMail(new \stdClass)->subject)
            ->all();

        $this->assertCount(3, $subjects);
        $this->assertStringContainsString('Verifikasi', $subjects[0]);
        $this->assertStringNotContainsString('Ditolak', $subjects[0]);
        $this->assertStringContainsString('Survei', $subjects[1]);
        $this->assertStringContainsString('Ditolak', $subjects[2]);
    }

    public function test_rejection_reason_appears_only_in_the_rejection_email(): void
    {
        $booking = $this->booking('document_review');
        $this->closeSubmissionWindow($booking);
        $booking->update(['status' => 'field_survey']);
        $booking->update(['status' => 'rejected', 'alasan_penolakan' => 'Lokasi tidak sesuai.']);

        $mails = collect($this->queuedOnDemand(BookingStatusChangedNotification::class))
            ->map(fn (BookingStatusChangedNotification $n): string => implode(' ', $n->toMail(new \stdClass)->introLines))
            ->all();

        $this->assertStringNotContainsString('Lokasi tidak sesuai.', $mails[0]);
        $this->assertStringContainsString('Lokasi tidak sesuai.', $mails[1]);
    }

    public function test_payment_emails_keep_the_status_of_each_event(): void
    {
        $booking = $this->booking('approved');
        $payment = BookingPayment::create([
            'booking_id' => $booking->id,
            'termin_ke' => 2,
            'tahun_ke' => 'Tahun ke-2',
            'status_pembayaran' => 'kode_terbit',
        ]);
        $payment->update(['status_pembayaran' => 'lunas']);

        $lines = collect($this->queuedOnDemand(PaymentStatusChangedNotification::class))
            ->map(fn (PaymentStatusChangedNotification $n): string => implode(' ', $n->toMail(new \stdClass)->introLines))
            ->all();

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('Surat Pemberitahuan Pembayaran', $lines[0]);
        $this->assertStringContainsString('lunas', $lines[1]);
    }

    public function test_admins_are_notified_when_the_applicant_sends_the_complete_document_package(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $inactiveAdmin = User::factory()->create(['role' => 'admin', 'is_active' => false]);
        $booking = $this->booking('pending');

        $files = [];
        foreach (['REQ_SURAT_PERMOHONAN', 'REQ_SURAT_PERNYATAAN', 'REQ_KTP', 'REQ_NPWP'] as $kode) {
            $files[$kode] = $this->pdf(strtolower($kode).'.pdf');
        }
        $this->actingAs($this->applicant)->post(route('booking.upload-all', $booking->kode_booking), ['documents' => $files])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($admin, ApplicantDocumentsSubmittedAdminNotification::class, function ($n) use ($booking, $admin): bool {
            $mail = $n->toMail($admin);

            return $n->booking->is($booking)
                && str_contains($mail->subject, $booking->kode_booking)
                && str_contains(implode(' ', $mail->introLines), '4 berkas');
        });
        Notification::assertNotSentTo($inactiveAdmin, ApplicantDocumentsSubmittedAdminNotification::class);
        Notification::assertNotSentTo($this->applicant, ApplicantDocumentsSubmittedAdminNotification::class);
    }

    public function test_admins_are_notified_when_a_revision_is_reuploaded_but_not_for_partial_uploads(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $booking = $this->booking('document_review');
        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => $this->requirementId('REQ_KTP'),
            'file_path' => 'booking-documents/lama.pdf',
            'file_name' => 'lama.pdf',
            'file_size' => 10,
            'status_verifikasi' => 'revision',
            'catatan' => 'Foto buram.',
        ]);

        // Unggahan baru yang belum melengkapi paket: tidak ada email ke petugas.
        $this->actingAs($this->applicant)->post(route('booking.upload-dokumen', $booking->kode_booking), [
            'booking_requirement_id' => $this->requirementId('REQ_NPWP'),
            'dokumen_file' => $this->pdf('npwp.pdf'),
        ])->assertSessionHasNoErrors();
        Notification::assertNotSentTo($admin, ApplicantDocumentsSubmittedAdminNotification::class);

        // Perbaikan berkas yang diminta revisi: petugas diberi tahu.
        $this->actingAs($this->applicant)->post(route('booking.upload-dokumen', $booking->kode_booking), [
            'booking_requirement_id' => $this->requirementId('REQ_KTP'),
            'dokumen_file' => $this->pdf('ktp-baru.pdf'),
        ])->assertSessionHasNoErrors();

        Notification::assertSentToTimes($admin, ApplicantDocumentsSubmittedAdminNotification::class, 1);
    }
}
