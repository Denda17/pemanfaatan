<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Hari libur nasional dan cuti bersama. Tidak dihitung sebagai hari kerja
 * pada batas waktu 5 hari kerja pengajuan.
 */
class PublicHoliday extends Model
{
    public const JENIS_LIBUR_NASIONAL = 'libur_nasional';

    public const JENIS_CUTI_BERSAMA = 'cuti_bersama';

    protected $fillable = ['tanggal', 'nama', 'jenis'];

    protected function casts(): array
    {
        return ['tanggal' => 'date'];
    }

    /**
     * @return array<string, string>
     */
    public static function jenisOptions(): array
    {
        return [
            self::JENIS_LIBUR_NASIONAL => 'Libur Nasional',
            self::JENIS_CUTI_BERSAMA => 'Cuti Bersama',
        ];
    }

    /**
     * Hari kerja = Senin-Jumat yang bukan hari libur terdaftar.
     *
     * @param  array<string, true>|null  $holidays  kumpulan tanggal libur (Y-m-d), diambil dari DB bila kosong
     */
    public static function isWorkingDay(Carbon $date, ?array $holidays = null): bool
    {
        if ($date->isWeekend()) {
            return false;
        }

        $holidays ??= self::holidaySet($date->copy()->startOfDay(), $date->copy()->endOfDay());

        return ! isset($holidays[$date->toDateString()]);
    }

    /**
     * Batas akhir setelah $workingDays hari kerja, dengan $start dihitung sebagai hari kerja ke-1
     * (bila $start bukan hari kerja, hitungan dimulai dari hari kerja berikutnya). Waktu dikembalikan pkl 23:59:59.
     */
    public static function endOfWorkingDays(Carbon $start, int $workingDays): Carbon
    {
        $current = $start->copy()->startOfDay();
        $holidays = self::holidaySet($current, $current->copy()->addDays(max(60, $workingDays * 4)));

        $counted = 0;
        while (true) {
            if (self::isWorkingDay($current, $holidays)) {
                $counted++;
                if ($counted >= $workingDays) {
                    return $current->endOfDay();
                }
            }
            $current->addDay();
        }
    }

    /**
     * @return array<string, true>
     */
    private static function holidaySet(Carbon $from, Carbon $to): array
    {
        return static::query()
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()])
            ->pluck('tanggal')
            ->mapWithKeys(fn ($tanggal): array => [Carbon::parse($tanggal)->toDateString() => true])
            ->all();
    }
}
