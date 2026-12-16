<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class BookingDocumentAccessController extends Controller
{
    /**
     * Tampilkan / stream berkas persyaratan booking secara aman bagi yang berhak.
     */
    public function viewDocument(Request $request, BookingDocument $document): BinaryFileResponse
    {
        $this->authorizeDocumentAccess($document);

        $path = $this->resolveFilePath($document->file_path);

        $this->logAccess('Lihat Dokumen', "BookingDocument #{$document->id} ({$document->requirement?->nama_persyaratan})", $document->booking);

        return $this->serveFile($path, $document->file_name ?? basename($path));
    }

    /**
     * Unduh berkas dokumen persyaratan booking.
     */
    public function downloadDocument(Request $request, BookingDocument $document): BinaryFileResponse
    {
        $this->authorizeDocumentAccess($document);

        $path = $this->resolveFilePath($document->file_path);

        $this->logAccess('Unduh Dokumen', "BookingDocument #{$document->id} ({$document->requirement?->nama_persyaratan})", $document->booking);

        return $this->serveFile($path, $document->file_name ?? basename($path), inline: false);
    }

    /**
     * Tampilkan / stream bukti setor termin kasda secara aman.
     */
    public function viewPaymentProof(Request $request, BookingPayment $payment): BinaryFileResponse
    {
        $booking = $payment->booking;
        $user = Auth::user();

        if (! $booking || ! $user?->can('view', $booking)) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk melihat bukti pembayaran ini.');
        }

        $path = $this->resolveFilePath($payment->file_path);

        $this->logAccess('Lihat Bukti Bayar', "BookingPayment #{$payment->id} (Termin ke-{$payment->termin_ke})", $booking);

        return $this->serveFile($path, $payment->file_name ?? basename($path));
    }

    /**
     * Tampilkan / stream SKPD (Surat Ketetapan Penerimaan Daerah) setoran termin.
     */
    public function viewSkpd(Request $request, BookingPayment $payment): BinaryFileResponse
    {
        $booking = $payment->booking;
        $user = Auth::user();

        if (! $booking || ! $user?->can('view', $booking)) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk melihat SKPD ini.');
        }

        if (! $payment->skpd_file_path) {
            abort(404, 'SKPD belum diunggah oleh petugas.');
        }

        $path = $this->resolveFilePath($payment->skpd_file_path);

        $this->logAccess('Lihat SKPD', "BookingPayment #{$payment->id} (Termin ke-{$payment->termin_ke})", $booking);

        return $this->serveFile($path, $payment->skpd_file_name ?? basename($path));
    }

    /**
     * Tampilkan / stream berkas kode bayar / surat tagihan termin secara aman.
     */
    public function viewBillingCode(Request $request, BookingPayment $payment): BinaryFileResponse
    {
        $booking = $payment->booking;
        $user = Auth::user();

        if (! $booking || ! $user?->can('view', $booking)) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk melihat kode pembayaran ini.');
        }

        if (! $payment->kode_bayar_file_path) {
            abort(404, 'Berkas kode pembayaran belum diunggah oleh petugas.');
        }

        $path = $this->resolveFilePath($payment->kode_bayar_file_path);

        $this->logAccess('Lihat Kode Bayar Termin', "BookingPayment #{$payment->id} (Termin ke-{$payment->termin_ke})", $booking);

        return $this->serveFile($path, $payment->kode_bayar_file_name ?? basename($path));
    }

    /**
     * Tampilkan / stream proposal bisnis secara aman.
     */
    public function viewProposal(Request $request, Booking $booking): BinaryFileResponse
    {
        $user = Auth::user();

        if (! $user?->can('view', $booking)) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk melihat proposal bisnis ini.');
        }

        if (! $booking->proposal_bisnis_path) {
            abort(404, 'Proposal bisnis belum diunggah untuk permohonan ini.');
        }

        $path = $this->resolveFilePath($booking->proposal_bisnis_path);

        $this->logAccess('Lihat Proposal Bisnis', "Proposal Bisnis Booking #{$booking->kode_booking}", $booking);

        return $this->serveFile($path, 'Proposal-'.$booking->kode_booking.'.pdf');
    }

    /**
     * Lihat berkas Berita Acara Seleksi / Beauty Contest (PDF).
     */
    public function viewBeritaAcaraSeleksi(Request $request, Booking $booking): BinaryFileResponse
    {
        $user = Auth::user();
        abort_unless($user?->can('view', $booking), 403, 'Akses ditolak.');

        if (! $booking->beauty_contest_berita_acara_path) {
            abort(404, 'Berita acara seleksi belum dilampirkan.');
        }

        $path = $this->resolveFilePath($booking->beauty_contest_berita_acara_path);

        $this->logAccess('Lihat Berita Acara Seleksi', "Booking #{$booking->id} ({$booking->kode_booking})", $booking);

        return $this->serveFile($path, 'Berita_Acara_Seleksi_Beauty_Contest.pdf');
    }

    /**
     * Tipe berkas yang boleh ditampilkan langsung di browser (inline). Tipe lain selalu diunduh.
     */
    private const INLINE_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Sajikan berkas dengan tipe hasil deteksi isi di server (bukan klaim pengunggah),
     * agar berkas berisi HTML/skrip tidak pernah dijalankan browser di domain aplikasi.
     */
    protected function serveFile(string $path, string $displayName, bool $inline = true): BinaryFileResponse
    {
        $detectedType = (string) mime_content_type($path);
        $isInlineSafe = in_array($detectedType, self::INLINE_MIME_TYPES, true);

        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => $isInlineSafe ? $detectedType : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ], false);

        $fallback = Str::of(Str::ascii($displayName))->replaceMatches('/[^A-Za-z0-9._ -]/', '_')->toString() ?: 'dokumen';

        $response->setContentDisposition(
            $inline && $isInlineSafe ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $displayName,
            $fallback,
        );

        // Dokumen berisi data pribadi: jangan disimpan cache bersama (proxy/CDN).
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Verifikasi otorisasi akses: Hanya pemilik akun atau admin yang berhak.
     */
    protected function authorizeDocumentAccess(BookingDocument $document): void
    {
        $user = Auth::user();

        if (! $user || ! $user->can('view', $document)) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk mengakses dokumen ini, atau dokumen ini merupakan arsip internal UPTD.');
        }
    }

    /**
     * Resolusi path berkas fisik dengan prioritas private disk (local) lalu fallback public.
     */
    protected function resolveFilePath(?string $relativePath): string
    {
        if (empty($relativePath)) {
            abort(404, 'Lokasi file tidak terdefinisi.');
        }

        // Cek disk private ('local' -> storage/app/private)
        if (Storage::disk('local')->exists($relativePath)) {
            return Storage::disk('local')->path($relativePath);
        }

        // Fallback cek disk public (transisi file lama)
        if (Storage::disk('public')->exists($relativePath)) {
            return Storage::disk('public')->path($relativePath);
        }

        abort(404, 'Berkas fisik tidak ditemukan di server.');
    }

    /**
     * Catat audit log jika diakses oleh admin atau untuk audit keamanan PDP.
     */
    protected function logAccess(string $action, string $target, Booking $booking): void
    {
        $user = Auth::user();
        if ($user && $user->isAdmin()) {
            Log::info(sprintf(
                '[AUDIT PDP] Admin ID: %d (%s) melakukan %s pada %s [Booking: %s, Pemohon: %s]',
                $user->id,
                $user->email,
                $action,
                $target,
                $booking->kode_booking,
                $booking->nama_pemohon
            ));
        }
    }
}
