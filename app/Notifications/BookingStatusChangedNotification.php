<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingStatusChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Status, label, alasan, dan batas PKS dipotret saat kejadian: email antrean dirender belakangan. */
    public string $status;

    public string $statusLabel;

    public ?string $rejectionReason;

    public ?string $signingDeadlineText;

    public ?string $cancellationCategory;

    public function __construct(public Booking $booking)
    {
        $this->status = (string) $booking->status;
        $this->statusLabel = (string) $booking->status_label;
        $this->rejectionReason = $booking->alasan_penolakan;
        $this->cancellationCategory = $booking->cancellationCategory;
        $this->signingDeadlineText = $booking->signingDeadline()?->locale('id')->translatedFormat('j F Y');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking;

        $message = (new MailMessage)
            ->subject("Status Permohonan {$booking->kode_booking}: {$this->statusLabel}")
            ->greeting("Yth. {$booking->nama_pemohon},")
            ->line("Status permohonan **{$booking->kode_booking}** untuk aset **{$booking->asset?->nama_objek}** kini: **{$this->statusLabel}**.")
            ->line($this->explanation());

        if (in_array($this->status, ['rejected', 'expired', 'cancelled'], true) && filled($this->rejectionReason)) {
            $message->line("Keterangan: {$this->rejectionReason}");
        }

        return $message->action('Lihat Status Permohonan', route('booking.status', $booking->kode_booking));
    }

    private function approvedExplanation(): string
    {
        $text = 'Keputusan Gubernur telah terbit. Lunasi uang sewa dan bukti setor akan diverifikasi petugas sebelum PKS ditandatangani.';

        return $this->signingDeadlineText
            ? $text.' Batas penandatanganan PKS: '.$this->signingDeadlineText.'.'
            : $text;
    }

    private function cancelledExplanation(): string
    {
        $reason = $this->cancellationCategory === 'batal_demi_hukum'
            ? 'Permohonan Anda dibatalkan karena batas waktu penandatanganan PKS (3 bulan sejak Keputusan Gubernur) telah terlampaui.'
            : 'Permohonan Anda telah dibatalkan oleh petugas UPTD.';

        return $reason.' Pembatalan ini tercatat dalam administrasi UPTD terkait aset tersebut, sehingga Anda tidak dapat mengajukan kembali untuk aset ini kecuali UPTD menetapkan lain. Untuk informasi lebih lanjut, silakan hubungi petugas UPTD.';
    }

    private function explanation(): string
    {
        return match ($this->status) {
            'document_review' => 'Dokumen Anda sedang diverifikasi oleh petugas. Periksa apakah ada berkas yang perlu direvisi.',
            'beauty_contest' => 'Permohonan Anda masuk tahap seleksi (beauty contest). Pantau jadwal dan informasi lokasi pada halaman status.',
            'field_survey' => 'Petugas akan melakukan peninjauan lapangan. Pantau informasi lanjutan pada halaman status.',
            'negotiation' => 'Permohonan Anda memasuki tahap Negosiasi. UPTD akan menghubungi Anda untuk membahas besaran sewa dan ketentuan perjanjian; pantau halaman status.',
            'governor_approval' => 'Permohonan Anda memasuki tahap Persetujuan Gubernur. UPTD memproses Keputusan Gubernur; pantau halaman status.',
            'approved' => $this->approvedExplanation(),
            'contract_signed' => 'PKS telah terbit. Silakan periksa kewajiban pembayaran pada halaman status.',
            'rejected' => 'Mohon maaf, permohonan Anda tidak dapat dilanjutkan.',
            'expired' => 'Permohonan gugur karena melewati batas waktu atau persyaratan belum lengkap.',
            'cancelled' => $this->cancelledExplanation(),
            default => 'Silakan periksa halaman status untuk informasi terbaru.',
        };
    }
}
