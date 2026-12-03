<?php

namespace Tests\Feature;

use App\Models\Asset;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WibTimezoneTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_application_and_database_session_run_in_wib(): void
    {
        $this->assertSame('Asia/Jakarta', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', now()->timezoneName);
        $this->assertSame('Asia/Jakarta', DB::selectOne('show timezone')->TimeZone);
    }

    public function test_saturday_early_morning_wib_counts_as_weekend_and_deadline_is_2359_wib_on_fifth_working_day(): void
    {
        // Sabtu 03:00 WIB = Jumat 20:00 UTC: sebelum perbaikan dianggap hari kerja ke-1 (Jumat).
        Carbon::setTestNow(Carbon::create(2026, 12, 5, 3, 0, 0, 'Asia/Jakarta'));

        $deadline = Asset::calculateBookingDeadline();

        $this->assertSame('2026-12-11 23:59:59', $deadline->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Jakarta', $deadline->timezoneName);
    }

    public function test_weekday_afternoon_wib_starts_counting_that_same_day(): void
    {
        // Kamis 15:00 WIB: hari klik adalah hari kerja ke-1, batas Rabu pekan berikutnya.
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 15, 0, 0, 'Asia/Jakarta'));

        $this->assertSame('2026-12-09 23:59:59', Asset::calculateBookingDeadline()->format('Y-m-d H:i:s'));
    }

    public function test_stored_deadline_keeps_the_wib_wall_clock_value_and_label(): void
    {
        $asset = Asset::factory()->create();
        $asset->update(['booking_deadline_at' => Carbon::create(2026, 12, 9, 23, 59, 59, 'Asia/Jakarta')]);

        $this->assertSame('2026-12-09 23:59:59', DB::table('assets')->where('id', $asset->id)->value('booking_deadline_at'));
        $this->assertStringContainsString('23:59 WIB', $asset->fresh()->formatted_booking_deadline);
    }
}
