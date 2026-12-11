<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks (Pengingat Jatuh Tempo BMD & Pembebasan Aset Otomatis)
|--------------------------------------------------------------------------
| Sesuai Permendagri No. 19 Tahun 2016 (Pasal 100), sistem secara harian
| mengevaluasi jatuh tempo kontrak sewa H-6 bulan dan mengembalikan aset
| yang masa sewanya telah berakhir ke status 'tersedia'.
*/
Schedule::command('bmd:check-expiring-leases')
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bmd-expiring-leases.log'));

/*
|--------------------------------------------------------------------------
| Evaluasi Batas Waktu Booking & Seleksi Peminat (Permendagri No. 7/2024)
|--------------------------------------------------------------------------
| Setiap 10 menit, sistem mengevaluasi booking yang melewati 5 hari kerja:
| 1. Membatalkan peminat yang tidak lengkap & mengembalikan aset ke 'tersedia'.
| 2. Menandai beauty contest bagi aset yang memiliki >= 2 peminat lengkap.
*/
Schedule::command('bmd:check-booking-deadlines')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bmd-booking-deadlines.log'));

/*
|--------------------------------------------------------------------------
| Pengingat Batas 3 Bulan Penandatanganan PKS
|--------------------------------------------------------------------------
| Sejak Keputusan Gubernur terbit, PKS harus ditandatangani dalam 3 bulan.
| Pemohon dan petugas diingatkan pada H-30, H-14, H-7, dan saat batas terlewat.
*/
Schedule::command('bmd:send-signing-reminders')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bmd-signing-reminders.log'));

/*
|--------------------------------------------------------------------------
| Pengingat Jatuh Tempo Pembayaran Termin Lanjutan
|--------------------------------------------------------------------------
| Penyewa skema bertahap diingatkan pada H-30 (kode billing sudah dapat diminta) dan H-7
| dengan tautan langsung ke bagian pembayaran pada halaman pengajuannya.
*/
Schedule::command('bmd:send-termin-reminders')
    ->dailyAt('07:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bmd-termin-reminders.log'));
