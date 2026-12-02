<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingSubmittedNotification extends Notification implements ShouldQueue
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
        return (new MailMessage)
            ->subject("Permohonan {$this->booking->kode_booking} Berhasil Dikirim")
            ->greeting("Yth. {$this->booking->nama_pemohon},")
            ->line("Permohonan pemanfaatan aset **{$this->booking->asset?->nama_objek}** telah kami terima dengan kode **{$this->booking->kode_booking}**.")
            ->line('Petugas UPTD akan menghubungi Anda melalui WhatsApp. Silakan lengkapi dokumen persyaratan agar permohonan dapat diproses.')
            ->action('Lihat Status Permohonan', route('booking.status', $this->booking->kode_booking));
    }
}
