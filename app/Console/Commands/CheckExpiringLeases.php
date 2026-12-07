<?php

namespace App\Console\Commands;

use App\Models\AssetPemanfaatan;
use App\Notifications\LeaseExpiryReminderNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class CheckExpiringLeases extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bmd:check-expiring-leases {--dry-run : Simulasi tanpa menyimpan perubahan ke database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Memeriksa masa berlaku sewa BMD sesuai Permendagri No. 19/2016 (Peringatan H-6 Bulan & Pembebasan Status Aset Kedaluwarsa)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $today = Carbon::today();
        $isDryRun = (bool) $this->option('dry-run');

        $this->info('=== PEMERIKSAAN JATUH TEMPO SEWA BMD JABAR (PERMENDAGRI 19/2016) ===');
        $this->line('Tanggal Evaluasi Sistem: '.$today->translatedFormat('d F Y'));
        if ($isDryRun) {
            $this->warn('[MODE DRY-RUN AKTIF] Perubahan tidak akan disimpan ke database.');
        }

        $records = AssetPemanfaatan::with('asset')
            ->whereNotNull('tanggal_akhir')
            ->where('status_perpanjangan', '!=', 'diperpanjang')
            ->get();

        $countWarning = 0;
        $countExpired = 0;
        $countFreedAssets = 0;
        $countActive = 0;

        foreach ($records as $item) {
            $endDate = Carbon::parse($item->tanggal_akhir)->startOfDay();
            $hMinus6Months = $endDate->copy()->subMonths(6)->startOfDay();

            // Kasus 1: Kontrak sudah melewati tanggal akhir (Kedaluwarsa / Selesai)
            if ($today->gt($endDate)) {
                if ($item->status_perpanjangan !== 'selesai') {
                    $this->warn("[-] Kontrak Selesai: ID #{$item->id} ({$item->nama_mitra}) berakhir pada {$endDate->format('d/m/Y')}");
                    if (! $isDryRun) {
                        $item->update(['status_perpanjangan' => 'selesai']);
                        if ($item->booking_id) {
                            // Kontrak hasil aplikasi: unit lalu induk dihitung ulang dari booking yang masih berjalan,
                            // termasuk bila kontrak lain pada aset/kompleks yang sama masih aktif.
                            $item->update(['kategori_status' => 'berakhir']);
                            $item->booking->syncUnitStatuses();
                            $item->asset?->syncBookingStatus();
                        }
                    }
                    $countExpired++;

                    // Periksa apakah aset perlu dikembalikan statusnya ke 'tersedia'
                    $activeLeasesCount = AssetPemanfaatan::where('asset_id', $item->asset_id)
                        ->where('id', '!=', $item->id)
                        ->where('status_perpanjangan', '!=', 'selesai')
                        ->where('tanggal_akhir', '>=', $today)
                        ->count();

                    if ($activeLeasesCount === 0 && $item->asset && $item->asset->status_ketersediaan !== 'tersedia') {
                        $this->info("    -> Mengembalikan aset '{$item->asset->nama_objek}' ke status TERSEDIA.");
                        if (! $isDryRun && ! $item->booking_id) {
                            $item->asset->update([
                                'status_ketersediaan' => 'tersedia',
                                'booking_opened_at' => null,
                                'booking_deadline_at' => null,
                            ]);
                        }
                        $countFreedAssets++;
                    }
                }
            }
            // Kasus 2: Kontrak berada dalam jendela H-6 Bulan sebelum jatuh tempo (Pasal 100 Permendagri 19/2016)
            elseif ($today->gte($hMinus6Months) && $today->lte($endDate)) {
                $daysRemaining = $today->diffInDays($endDate, false);
                if ($item->status_perpanjangan !== 'peringatan_jatuh_tempo') {
                    $this->comment("[!] Peringatan Dini (H-{$daysRemaining} hari): ID #{$item->id} ({$item->nama_mitra}) batas jatuh tempo {$endDate->format('d/m/Y')}");
                    if (! $isDryRun) {
                        $item->update(['status_perpanjangan' => 'peringatan_jatuh_tempo']);
                    }
                }
                $countWarning++;
            }
            // Kasus 3: Kontrak masih aman (> 6 bulan)
            else {
                if ($item->status_perpanjangan === 'peringatan_jatuh_tempo') {
                    if (! $isDryRun) {
                        $item->update(['status_perpanjangan' => 'aktif']);
                    }
                }
                $countActive++;
            }
        }

        $countReminders = $this->remindTenants($isDryRun);

        $this->newLine();
        $this->table(
            ['Metrik Evaluasi', 'Jumlah'],
            [
                ['Masa Sewa Aktif Aman (> 6 bulan)', $countActive],
                ['Peringatan Dini Jatuh Tempo (H-6 bulan)', $countWarning],
                ['Kontrak Berakhir / Kedaluwarsa', $countExpired],
                ['Aset BMD Dikembalikan ke Status Siap Sewa', $countFreedAssets],
                ['Pengingat Email ke Penyewa'.($isDryRun ? ' (simulasi)' : ''), $countReminders],
            ]
        );

        $this->info('Pemeriksaan jatuh tempo sewa BMD berhasil dijalankan.');

        return Command::SUCCESS;
    }

    /**
     * Ingatkan penyewa yang masa sewanya masuk jendela peringatan, satu kali per tanggal akhir.
     * Memakai status laporan yang sama dengan Laporan Sewa dan portal, sehingga ketiganya sejalan sampai ke hari.
     */
    private function remindTenants(bool $isDryRun): int
    {
        $count = 0;

        AssetPemanfaatan::query()
            ->with(['user', 'booking', 'asset'])
            ->where('kategori_status', 'sewa_aktif')
            ->where(fn ($q) => $q->whereNull('status_perpanjangan')->orWhere('status_perpanjangan', '!=', 'diperpanjang'))
            ->statusLaporan('akan_berakhir')
            ->get()
            ->each(function (AssetPemanfaatan $lease) use ($isDryRun, &$count): void {
                if ($lease->pengingat_jatuh_tempo_untuk?->toDateString() === $lease->tanggal_akhir->toDateString()) {
                    return;
                }

                $email = $lease->reminderEmail();

                if (! $email) {
                    $this->warn("[!] Pengingat tidak terkirim (tanpa email): ID #{$lease->id} ({$lease->nama_mitra}), hubungi {$lease->kontak_mitra}");

                    return;
                }

                $this->line("[@] Pengingat jatuh tempo ke {$email}: ID #{$lease->id} ({$lease->nama_mitra}), berakhir {$lease->tanggal_akhir->format('d/m/Y')}");

                if (! $isDryRun) {
                    Notification::route('mail', [$email => $lease->nama_mitra])->notify(new LeaseExpiryReminderNotification($lease));
                    $lease->forceFill(['pengingat_jatuh_tempo_untuk' => $lease->tanggal_akhir])->saveQuietly();
                }

                $count++;
            });

        return $count;
    }
}
