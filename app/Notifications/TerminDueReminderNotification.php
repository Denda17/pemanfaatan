<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\BookingPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Pengingat jatuh tempo pembayaran termin lanjutan ke penyewa.
 * $stage: hari tersisa sebelum jatuh tempo (30 atau 7). Tombol membuka halaman pengajuan pada bagian pembayaran.
 */
class TerminDueReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Data dipotret saat kejadian: email antrean dirender belakangan. */
    public string $kodeBooking;

    public string $tenantName;

    public string $objectName;

    public int $terminKe;

    public string $nominalText;

    public string $dueDateText;

    public bool $codeRequested;

    public function __construct(Booking $booking, BookingPayment $payment, public int $stage)
    {
        $this->kodeBooking = $booking->kode_booking;
        $this->tenantName = (string) $booking->nama_pemohon;
        $this->objectName = (string) $booking->asset?->nama_objek;
        $this->terminKe = (int) $payment->termin_ke;
        $this->nominalText = 'Rp '.number_format((float) $payment->nominal_kewajiban, 0, ',', '.');
        $this->dueDateText = (string) $payment->tanggal_jatuh_tempo?->locale('id')->translatedFormat('j F Y');
        $this->codeRequested = $payment->status_pembayaran !== BookingPayment::STATUS_SCHEDULED || $payment->hasIssuedPaymentCode();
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
        $message = (new MailMessage)
            ->subject("Pengingat: Pembayaran Termin ke-{$this->terminKe} Jatuh Tempo {$this->dueDateText} ({$this->kodeBooking})")
            ->greeting("Yth. {$this->tenantName},")
            ->line("Pembayaran uang sewa **Termin ke-{$this->terminKe}** ({$this->nominalText}) untuk **{$this->objectName}** jatuh tempo pada **{$this->dueDateText}** ({$this->stage} hari lagi).");

        if ($this->codeRequested) {
            return $message
                ->line('Kode billing sudah diminta. Segera setor ke Kas Umum Daerah dan unggah bukti setor pada halaman pengajuan Anda.')
                ->action('Buka Halaman Pembayaran', $this->paymentUrl());
        }

        return $message
            ->line('Kode billing sudah dapat diminta. Klik tombol di bawah untuk membuka halaman pengajuan Anda, lalu pilih Minta Kode Billing pada Termin ke-'.$this->terminKe.'.')
            ->action('Minta Kode Billing', $this->paymentUrl());
    }

    private function paymentUrl(): string
    {
        return route('booking.status', ['kode' => $this->kodeBooking, 'fokus' => 'pembayaran-sewa']).'#pembayaran-sewa';
    }
}
