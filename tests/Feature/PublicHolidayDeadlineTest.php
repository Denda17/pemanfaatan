<?php

namespace Tests\Feature;

use App\Filament\Resources\PublicHolidayResource\Pages\ManagePublicHolidays;
use App\Models\Asset;
use App\Models\PublicHoliday;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class PublicHolidayDeadlineTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        PublicHoliday::query()->delete();
    }

    private function deadline(string $from): string
    {
        return Asset::calculateBookingDeadline(Carbon::parse($from, 'Asia/Jakarta'))->format('Y-m-d H:i:s');
    }

    public function test_without_holidays_deadline_is_fifth_weekday(): void
    {
        // Senin 7 Des 2026 -> Jumat 11 Des.
        $this->assertSame('2026-12-11 23:59:59', $this->deadline('2026-12-07 10:00'));
    }

    public function test_a_holiday_inside_the_window_pushes_deadline_by_one_working_day(): void
    {
        PublicHoliday::create(['tanggal' => '2026-12-09', 'nama' => 'Libur Uji']);

        $this->assertSame('2026-12-14 23:59:59', $this->deadline('2026-12-07 10:00'));
    }

    public function test_holiday_on_the_click_day_moves_the_start_to_next_working_day(): void
    {
        PublicHoliday::create(['tanggal' => '2026-12-07', 'nama' => 'Libur Uji']);

        $this->assertSame('2026-12-14 23:59:59', $this->deadline('2026-12-07 10:00'));
    }

    public function test_holiday_on_a_weekend_changes_nothing(): void
    {
        PublicHoliday::create(['tanggal' => '2026-12-12', 'nama' => 'Libur Sabtu']);

        $this->assertSame('2026-12-11 23:59:59', $this->deadline('2026-12-07 10:00'));
    }

    public function test_consecutive_holidays_and_weekend_are_all_skipped(): void
    {
        PublicHoliday::create(['tanggal' => '2026-12-24', 'nama' => 'Cuti Bersama Natal', 'jenis' => PublicHoliday::JENIS_CUTI_BERSAMA]);
        PublicHoliday::create(['tanggal' => '2026-12-25', 'nama' => 'Natal']);

        // Rabu 23 Des: hari ke-1 = 23, lalu 24/25 libur, 26-27 akhir pekan, 28, 29, 30, 31 -> ke-5 = Kamis 31 Des.
        $this->assertSame('2026-12-31 23:59:59', $this->deadline('2026-12-23 08:00'));
    }

    public function test_admin_can_manage_holiday_calendar(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);

        Livewire::actingAs($admin)
            ->test(ManagePublicHolidays::class)
            ->callAction('create', ['tanggal' => '2026-12-30', 'nama' => 'Libur Tambahan', 'jenis' => PublicHoliday::JENIS_CUTI_BERSAMA])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('public_holidays', ['nama' => 'Libur Tambahan', 'jenis' => 'cuti_bersama']);
    }
}
