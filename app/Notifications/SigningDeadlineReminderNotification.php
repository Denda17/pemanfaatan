<?php

namespace App\Notifications;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Pengingat batas 3 bulan penandatanganan PKS sejak Keputusan Gubernur terbit.
 * $stage: 30, 14, 7 (hari tersisa) atau 0 (batas sudah terlewat).
 */
class SigningDeadlineReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Data dipotret saat kejadian: email antrean dirender belakangan. */
    public string $deadlineText;

    public function __construct(public Booking $booking, public int $stage)
    {
        $this->deadlineText = (string) $booking->signingDeadline()?->locale('id')->translatedFormat('j F Y');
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
        $isStaff = $notifiable instanceof User;
        $lapsed = $this->stage === 0;

        $subject = $lapsed
            ? "Batas Penandatanganan PKS Terlewat: {$booking->kode_booking}"
            : "Pengingat: {$this->stage} Hari Lagi Batas Penandatanganan PKS {$booking->kode_booking}";

        $message = (new MailMessage)->subject($subject);

        $message->greeting($isStaff ? 'Yth. Petugas UPTD,' : "Yth. {$booking->nama_pemohon},");

        $message->line($lapsed
            ? "Batas penandatanganan PKS untuk permohonan **{$booking->kode_booking}** ({$booking->asset?->nama_objek}) telah terlewat pada {$this->deadlineText}."
            : "Batas penandatanganan PKS untuk permohonan **{$booking->kode_booking}** ({$booking->asset?->nama_objek}) jatuh pada **{$this->deadlineText}** (3 bulan sejak Keputusan Gubernur).");

        if ($isStaff) {
            $message->line($lapsed
                ? 'Permohonan belum dapat ditandatangani. Tindak lanjuti sesuai ketentuan.'
                : 'Pastikan PKS dan pembayaran uang sewa terverifikasi sebelum batas tersebut.');

            return $message->action('Buka di Panel Admin', BookingResource::getUrl('edit', ['record' => $booking]));
        }

        $message->line($lapsed
            ? 'Hubungi petugas UPTD untuk informasi tindak lanjut.'
            : 'Segera lunasi uang sewa dan lengkapi berkas agar PKS dapat ditandatangani tepat waktu.');

        return $message->action('Lihat Status Permohonan', route('booking.status', $booking->kode_booking));
    }
}
