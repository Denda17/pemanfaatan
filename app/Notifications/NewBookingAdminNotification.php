<?php

namespace App\Notifications;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewBookingAdminNotification extends Notification implements ShouldQueue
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
            ->subject("Permohonan Baru {$this->booking->kode_booking}")
            ->line("Ada permohonan baru untuk aset **{$this->booking->asset?->nama_objek}** dari {$this->booking->nama_pemohon}.")
            ->line('Mohon segera ditindaklanjuti (hubungi pemohon dan verifikasi berkas).')
            ->action('Buka di Panel Admin', BookingResource::getUrl('edit', ['record' => $this->booking]));
    }
}
