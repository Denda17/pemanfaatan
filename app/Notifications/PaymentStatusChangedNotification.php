<?php

namespace App\Notifications;

use App\Models\BookingPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentStatusChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Status pembayaran dipotret saat kejadian: email antrean dirender belakangan. */
    public string $paymentStatus;

    public string $paymentStatusLabel;

    public function __construct(public BookingPayment $payment)
    {
        $this->paymentStatus = (string) $payment->status_pembayaran;
        $this->paymentStatusLabel = (string) $payment->status_label;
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
        $booking = $this->payment->booking;
        $termin = "Termin ke-{$this->payment->termin_ke}";

        $line = match ($this->paymentStatus) {
            'kode_terbit' => "Surat Pemberitahuan Pembayaran (Kode Billing) untuk {$termin} telah terbit. Silakan lakukan pembayaran dan unggah bukti setor.",
            'lunas' => "Pembayaran {$termin} telah diverifikasi dan dinyatakan lunas.",
            'ditolak' => "Bukti pembayaran {$termin} perlu diperbaiki. Silakan periksa catatan petugas dan unggah ulang.",
            default => "Status pembayaran {$termin} diperbarui: {$this->paymentStatusLabel}.",
        };

        $mail = (new MailMessage)
            ->subject("Pembayaran {$termin} - {$this->paymentStatusLabel}")
            ->greeting("Yth. {$booking->nama_pemohon},")
            ->line($line);

        if ($this->paymentStatus === 'lunas' && filled($this->payment->id_registrasi_skpd)) {
            $mail->line("SKPD (Surat Ketetapan Penerimaan Daerah) telah terbit dengan ID Registrasi **{$this->payment->id_registrasi_skpd}**. Dokumen dapat dilihat pada halaman status pembayaran.");
        }

        if ($this->paymentStatus === 'ditolak' && filled($this->payment->catatan)) {
            $mail->line("Catatan petugas: {$this->payment->catatan}");
        }

        return $mail
            ->line("Kode permohonan: **{$booking->kode_booking}**")
            ->action('Lihat Status Pembayaran', route('booking.status', $booking->kode_booking));
    }
}
