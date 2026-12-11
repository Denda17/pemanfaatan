<?php

namespace App\Console\Commands;

use App\Models\BookingPayment;
use App\Notifications\TerminDueReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class SendTerminDueReminders extends Command
{
    protected $signature = 'bmd:send-termin-reminders {--dry-run : Simulasi tanpa mengirim email atau menyimpan perubahan}';

    protected $description = 'Kirim pengingat H-30 dan H-7 jatuh tempo pembayaran termin lanjutan (termin ke-2 dst.) ke penyewa';

    /**
     * Hari tersisa yang memicu pengingat. H-30 mengikuti jendela permintaan kode billing,
     * sehingga tombol "Minta Kode Billing" di email selalu sudah tampil.
     *
     * @return array<int, int>
     */
    private function reminderDays(): array
    {
        return [BookingPayment::CODE_REQUEST_WINDOW_DAYS, 7];
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sent = 0;

        BookingPayment::query()
            ->where('termin_ke', '>=', 2)
            ->whereNotNull('tanggal_jatuh_tempo')
            ->whereNotIn('status_pembayaran', ['lunas', 'pending_verifikasi'])
            ->whereHas('booking', fn ($q) => $q->where('status', 'contract_signed'))
            ->with('booking.asset')
            ->each(function (BookingPayment $payment) use ($dryRun, &$sent): void {
                $stage = $this->dueStage($payment);

                if ($stage === null) {
                    // Jatuh tempo digeser jauh atau sudah lewat: izinkan pengingat berikutnya.
                    if ($payment->reminder_stage !== null && $payment->days_until_due > BookingPayment::CODE_REQUEST_WINDOW_DAYS && ! $dryRun) {
                        $payment->forceFill(['reminder_stage' => null])->saveQuietly();
                    }

                    return;
                }

                if ($payment->reminder_stage !== null && $stage >= $payment->reminder_stage) {
                    return;
                }

                $booking = $payment->booking;

                if (blank($booking->email)) {
                    $this->warn("[!] {$booking->kode_booking} termin {$payment->termin_ke}: tanpa email, pengingat dilewati.");

                    return;
                }

                $this->line("{$booking->kode_booking} termin {$payment->termin_ke}: pengingat H-{$stage} ke {$booking->email}");

                if (! $dryRun) {
                    Notification::route('mail', [$booking->email => $booking->nama_pemohon])
                        ->notify(new TerminDueReminderNotification($booking, $payment, $stage));
                    $payment->forceFill(['reminder_stage' => $stage])->saveQuietly();
                }

                $sent++;
            });

        $this->info("Pengingat jatuh tempo termin diproses: {$sent}.");

        return self::SUCCESS;
    }

    /**
     * Tahap pengingat yang berlaku hari ini, atau null bila jatuh tempo masih lebih dari 30 hari atau sudah lewat.
     */
    private function dueStage(BookingPayment $payment): ?int
    {
        $daysLeft = $payment->days_until_due;

        if ($daysLeft === null || $daysLeft < 0) {
            return null;
        }

        foreach (array_reverse($this->reminderDays()) as $threshold) {
            if ($daysLeft <= $threshold) {
                return $threshold;
            }
        }

        return null;
    }
}
