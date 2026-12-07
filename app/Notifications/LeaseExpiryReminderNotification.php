<?php

namespace App\Notifications;

use App\Models\AssetPemanfaatan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Pengingat ke penyewa bahwa masa sewa akan berakhir dalam jendela peringatan.
 */
class LeaseExpiryReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Data dipotret saat kejadian: email antrean dirender belakangan. */
    public string $tenantName;

    public string $objectName;

    public string $endDateText;

    public function __construct(AssetPemanfaatan $lease)
    {
        $this->tenantName = (string) $lease->nama_mitra;
        $this->objectName = (string) $lease->asset?->nama_objek;
        $this->endDateText = (string) $lease->tanggal_akhir?->locale('id')->translatedFormat('j F Y');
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
        return (new MailMessage)
            ->subject("Masa Sewa Akan Berakhir: {$this->objectName}")
            ->greeting("Yth. {$this->tenantName},")
            ->line("Masa sewa **{$this->objectName}** akan berakhir pada **{$this->endDateText}**.")
            ->line('Apabila Anda berencana melanjutkan pemanfaatan, mohon hubungi UPTD Pengamanan dan Pemanfaatan Aset sebelum masa sewa berakhir agar prosesnya dapat disiapkan tepat waktu.')
            ->action('Lihat Sewa Saya', route('lease.my'));
    }
}
