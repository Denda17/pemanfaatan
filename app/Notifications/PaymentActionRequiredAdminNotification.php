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

    public function __construct(public BookingPayment $payment) {}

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

        $task = $this->payment->status_pembayaran === 'kode_diminta'
            ? "Pemohon meminta kode bayar untuk {$termin}. Mohon terbitkan kode pembayaran."
            : "Pemohon mengunggah bukti bayar {$termin}. Mohon diverifikasi.";

        return (new MailMessage)
            ->subject("Tindakan Diperlukan: Pembayaran {$booking->kode_booking}")
            ->line($task)
            ->line("Kode permohonan: **{$booking->kode_booking}** ({$booking->nama_pemohon})")
            ->action('Buka di Panel Admin', BookingResource::getUrl('edit', ['record' => $booking]));
    }
}
