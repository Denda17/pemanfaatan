<?php

namespace App\Notifications;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Memberi tahu petugas bahwa pemohon sudah melengkapi atau memperbaiki berkas dan menunggu verifikasi.
 */
class ApplicantDocumentsSubmittedAdminNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Booking $booking, public string $summary) {}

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

        return (new MailMessage)
            ->subject("Berkas Menunggu Verifikasi: {$booking->kode_booking}")
            ->line("Pemohon {$this->summary}. Mohon diverifikasi.")
            ->line("Kode permohonan: **{$booking->kode_booking}** ({$booking->nama_pemohon})")
            ->action('Buka di Panel Admin', BookingResource::getUrl('edit', ['record' => $booking]));
    }
}
