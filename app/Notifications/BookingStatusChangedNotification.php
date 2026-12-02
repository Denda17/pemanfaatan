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

    public function __construct(public Booking $booking) {}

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
            ->subject("Status Permohonan {$booking->kode_booking}: {$booking->status_label}")
            ->greeting("Yth. {$booking->nama_pemohon},")
            ->line("Status permohonan **{$booking->kode_booking}** untuk aset **{$booking->asset?->nama_objek}** kini: **{$booking->status_label}**.")
            ->line($this->explanation());

        if (in_array($booking->status, ['rejected', 'expired', 'cancelled'], true) && filled($booking->alasan_penolakan)) {
            $message->line("Keterangan: {$booking->alasan_penolakan}");
        }

        return $message->action('Lihat Status Permohonan', route('booking.status', $booking->kode_booking));
    }

    private function approvedExplanation(): string
    {
        $deadline = $this->booking->signingDeadline();
        $text = 'Keputusan Gubernur telah terbit. Lunasi uang sewa dan bukti setor akan diverifikasi petugas sebelum PKS ditandatangani.';

        return $deadline
            ? $text.' Batas penandatanganan PKS: '.$deadline->locale('id')->translatedFormat('j F Y').'.'
            : $text;
    }

    private function explanation(): string
    {
        return match ($this->booking->status) {
            'document_review' => 'Dokumen Anda sedang diverifikasi oleh petugas. Periksa apakah ada berkas yang perlu direvisi.',
            'beauty_contest' => 'Permohonan Anda masuk tahap seleksi (beauty contest). Pantau jadwal dan informasi lokasi pada halaman status.',
            'field_survey' => 'Petugas akan melakukan peninjauan lapangan. Pantau informasi lanjutan pada halaman status.',
            'governor_approval' => 'Permohonan Anda memasuki tahap Persetujuan Gubernur. UPTD memproses Keputusan Gubernur; pantau halaman status.',
            'approved' => $this->approvedExplanation(),
            'contract_signed' => 'PKS telah terbit. Silakan periksa kewajiban pembayaran pada halaman status.',
            'rejected' => 'Mohon maaf, permohonan Anda tidak dapat dilanjutkan.',
            'expired' => 'Permohonan gugur karena melewati batas waktu atau persyaratan belum lengkap.',
            'cancelled' => 'Permohonan Anda telah dibatalkan.',
            default => 'Silakan periksa halaman status untuk informasi terbaru.',
        };
    }
}
