<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BookingDeadlineSchedulingTest extends TestCase
{
    use DatabaseTransactions;

    private User $applicant;

    private Asset $asset;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->applicant = User::factory()->create(['role' => 'peminat']);
        $this->asset = Asset::factory()->create([
            'status_ketersediaan' => 'proses_booking',
            'booking_opened_at' => now()->subDays(7),
            'booking_deadline_at' => now()->subDay(),
        ]);
        $this->booking = Booking::create([
            'asset_id' => $this->asset->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Telat',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);
    }

    public function test_opening_status_page_does_not_change_an_overdue_booking(): void
    {
        $this->actingAs($this->applicant)
            ->get(route('booking.status', $this->booking->kode_booking))
            ->assertOk();

        $this->assertSame('pending', $this->booking->fresh()->status);
        $this->assertSame('proses_booking', $this->asset->fresh()->status_ketersediaan);
    }

    public function test_scheduled_command_expires_the_overdue_booking(): void
    {
        $this->artisan('bmd:check-booking-deadlines')->assertSuccessful();

        $this->assertSame('expired', $this->booking->fresh()->status);
        $this->assertSame('tersedia', $this->asset->fresh()->status_ketersediaan);
    }

    public function test_deadline_check_is_registered_in_the_scheduler(): void
    {
        $registered = collect(app(Schedule::class)->events())
            ->contains(fn ($event) => str_contains($event->command, 'bmd:check-booking-deadlines'));

        $this->assertTrue($registered);
    }
}
