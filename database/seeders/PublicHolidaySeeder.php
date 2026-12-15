<?php

namespace Database\Seeders;

use App\Models\PublicHoliday;
use Illuminate\Database\Seeder;

/**
 * Hari libur nasional dan cuti bersama 2026 (SKB 3 Menteri). Periksa kembali terhadap SKB resmi;
 * perubahan dapat dilakukan lewat menu Kalender Hari Libur.
 */
class PublicHolidaySeeder extends Seeder
{
    public function run(): void
    {
        $nasional = PublicHoliday::JENIS_LIBUR_NASIONAL;
        $cuti = PublicHoliday::JENIS_CUTI_BERSAMA;

        $rows = [
            ['2026-01-01', 'Tahun Baru 2026 Masehi', $nasional],
            ['2026-01-16', 'Isra Mikraj Nabi Muhammad SAW', $nasional],
            ['2026-02-16', 'Cuti Bersama Tahun Baru Imlek', $cuti],
            ['2026-02-17', 'Tahun Baru Imlek 2577 Kongzili', $nasional],
            ['2026-03-18', 'Cuti Bersama Hari Suci Nyepi', $cuti],
            ['2026-03-19', 'Hari Suci Nyepi Tahun Baru Saka 1948', $nasional],
            ['2026-03-20', 'Cuti Bersama Idulfitri 1447 H', $cuti],
            ['2026-03-21', 'Idulfitri 1447 H', $nasional],
            ['2026-03-22', 'Idulfitri 1447 H', $nasional],
            ['2026-03-23', 'Cuti Bersama Idulfitri 1447 H', $cuti],
            ['2026-03-24', 'Cuti Bersama Idulfitri 1447 H', $cuti],
            ['2026-04-03', 'Wafat Yesus Kristus', $nasional],
            ['2026-04-05', 'Kebangkitan Yesus Kristus (Paskah)', $nasional],
            ['2026-05-01', 'Hari Buruh Internasional', $nasional],
            ['2026-05-14', 'Kenaikan Yesus Kristus', $nasional],
            ['2026-05-15', 'Cuti Bersama Kenaikan Yesus Kristus', $cuti],
            ['2026-05-27', 'Iduladha 1447 H', $nasional],
            ['2026-05-28', 'Cuti Bersama Iduladha 1447 H', $cuti],
            ['2026-05-31', 'Hari Raya Waisak 2570 BE', $nasional],
            ['2026-06-01', 'Hari Lahir Pancasila', $nasional],
            ['2026-06-16', 'Tahun Baru Islam 1448 H', $nasional],
            ['2026-08-17', 'Hari Kemerdekaan Republik Indonesia', $nasional],
            ['2026-08-25', 'Maulid Nabi Muhammad SAW', $nasional],
            ['2026-12-24', 'Cuti Bersama Natal', $cuti],
            ['2026-12-25', 'Hari Raya Natal', $nasional],
        ];

        foreach ($rows as [$tanggal, $nama, $jenis]) {
            PublicHoliday::updateOrCreate(['tanggal' => $tanggal], ['nama' => $nama, 'jenis' => $jenis]);
        }
    }
}
