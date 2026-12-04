<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\User;
use App\Notifications\SigningDeadlineReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class SendSigningDeadlineReminders extends Command
{
    /** Hari tersisa yang memicu pengingat; 0 dipakai untuk batas yang sudah terlewat. */
    public const REMINDER_DAYS = [30, 14, 7];

    protected $signature = 'bmd:send-signing-reminders {--dry-run : Simulasi tanpa mengirim email atau menyimpan perubahan}';

    protected $description = 'Kirim pengingat H-30, H-14, H-7, dan batas terlewat untuk penandatanganan PKS (3 bulan sejak Keputusan Gubernur terbit)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sent = 0;

        Booking::query()
            ->where('status', 'approved')
            ->with(['asset', 'documents.requirement', 'petugasUptd'])
            ->each(function (Booking $booking) use ($dryRun, &$sent): void {
                $stage = $this->dueStage($booking);

                if ($stage === null) {
                    // Tanggal Kepgub dikoreksi sehingga batas mundur jauh: izinkan pengingat berikutnya.
                    if ($booking->signing_reminder_stage !== null && ! $dryRun) {
                        $booking->forceFill(['signing_reminder_stage' => null])->saveQuietly();
                    }

                    return;
                }

                $lastStage = $booking->signing_reminder_stage;

                if ($lastStage !== null && $stage >= $lastStage) {
                    return;
                }

                $this->line("{$booking->kode_booking}: pengingat tahap ".($stage === 0 ? 'batas terlewat' : "H-{$stage}"));

                if (! $dryRun) {
                    $this->notify($booking, $stage);
                    $booking->forceFill(['signing_reminder_stage' => $stage])->saveQuietly();
                }

                $sent++;
            });

        $this->info("Pengingat batas PKS diproses: {$sent}.");

        return self::SUCCESS;
    }

    /**
     * Tahap pengingat yang berlaku hari ini, atau null bila batas belum ada / masih lebih dari 30 hari.
     */
    private function dueStage(Booking $booking): ?int
    {
        $deadline = $booking->signingDeadline();

        if ($deadline === null) {
            return null;
        }

        if ($booking->isSigningDeadlineLapsed()) {
            return 0;
        }

        $daysLeft = (int) now()->startOfDay()->diffInDays($deadline->copy()->startOfDay(), false);

        foreach (array_reverse(self::REMINDER_DAYS) as $threshold) {
            if ($daysLeft <= $threshold) {
                return $threshold;
            }
        }

        return null;
    }

    private function notify(Booking $booking, int $stage): void
    {
        if (filled($booking->email)) {
            Notification::route('mail', [$booking->email => $booking->nama_pemohon])
                ->notify(new SigningDeadlineReminderNotification($booking, $stage));
        }

        $staff = $booking->petugasUptd?->is_active
            ? collect([$booking->petugasUptd])
            : User::query()->where('role', 'admin')->where('is_active', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::send($staff, new SigningDeadlineReminderNotification($booking, $stage));
        }
    }
}
