<?php

namespace App\Notifications;

use App\Filament\Resources\BookingResource;
use App\Models\BookingPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentActionRequiredAdminNotification extends Notification implements ShouldQueue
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

        $task = $this->paymentStatus === 'kode_diminta'
            ? "Pemohon meminta Surat Pemberitahuan Pembayaran (Kode Billing) untuk {$termin}. Mohon unggah suratnya."
            : "Pemohon mengunggah bukti bayar {$termin}. Mohon diverifikasi.";

        return (new MailMessage)
            ->subject("Tindakan Diperlukan: Pembayaran {$booking->kode_booking}")
            ->line($task)
            ->line("Kode permohonan: **{$booking->kode_booking}** ({$booking->nama_pemohon})")
            ->action('Buka di Panel Admin', BookingResource::getUrl('edit', ['record' => $booking]));
    }
}
