<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Notifications\SigningDeadlineReminderNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SigningDeadlineReminderTest extends TestCase
{
    use DatabaseTransactions;

    private const KEPGUB_DATE = '2026-03-10';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function booking(string $status = 'approved', string $kepgubDate = self::KEPGUB_DATE): Booking
    {
        $owner = User::factory()->create(['role' => 'peminat']);

        $booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $owner->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $owner->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ]);

        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => $kepgubDate,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);

        return $booking;
    }

    /** Tetapkan waktu sistem $days hari sebelum batas PKS booking (batas = tanggal Kepgub + 3 bulan). */
    private function travelToDaysBeforeDeadline(Booking $booking, int $days): void
    {
        Carbon::setTestNow($booking->fresh()->signingDeadline()->copy()->startOfDay()->subDays($days)->setTime(7, 0));
    }

    private function runReminders(string ...$options): void
    {
        $this->artisan('bmd:send-signing-reminders', array_fill_keys($options, true))->assertSuccessful();
    }

    private function reminderCountFor(Booking $booking, int $stage): int
    {
        return Notification::sent(User::class, SigningDeadlineReminderNotification::class)
            ->filter(fn ($n) => $n->booking->is($booking) && $n->stage === $stage)
            ->count();
    }

    public function test_no_reminder_is_sent_while_the_deadline_is_more_than_thirty_days_away(): void
    {
        $booking = $this->booking();
        $this->travelToDaysBeforeDeadline($booking, 31);

        $this->runReminders();

        Notification::assertSentTimes(SigningDeadlineReminderNotification::class, 0);
        $this->assertNull($booking->fresh()->signing_reminder_stage);
    }

    public function test_each_stage_is_sent_once_to_the_applicant_and_active_admins(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'admin', 'is_active' => false]);
        $booking = $this->booking();

        foreach ([30, 14, 7] as $stage) {
            $this->travelToDaysBeforeDeadline($booking, $stage);
            $this->runReminders();
            $this->runReminders();

            $this->assertSame($stage, $booking->fresh()->signing_reminder_stage);
        }

        Notification::assertSentOnDemandTimes(SigningDeadlineReminderNotification::class, 3);
        Notification::assertSentToTimes($admin, SigningDeadlineReminderNotification::class, 3);
        Notification::assertNotSentTo($inactive, SigningDeadlineReminderNotification::class);
    }

    public function test_a_late_first_run_sends_only_the_current_stage(): void
    {
        $booking = $this->booking();
        $this->travelToDaysBeforeDeadline($booking, 5);

        $this->runReminders();

        Notification::assertSentOnDemandTimes(SigningDeadlineReminderNotification::class, 1);
        $this->assertSame(7, $booking->fresh()->signing_reminder_stage);
    }

    public function test_the_assigned_active_officer_is_notified_instead_of_every_admin(): void
    {
        $officer = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $booking = $this->booking();
        $booking->update(['petugas_uptd_id' => $officer->id]);
        $this->travelToDaysBeforeDeadline($booking, 14);

        $this->runReminders();

        Notification::assertSentTo($officer, SigningDeadlineReminderNotification::class);
        Notification::assertNotSentTo($other, SigningDeadlineReminderNotification::class);
    }

    public function test_a_lapsed_deadline_sends_one_final_notice(): void
    {
        $booking = $this->booking();
        Carbon::setTestNow($booking->signingDeadline()->copy()->addDay()->setTime(7, 0));

        $this->runReminders();
        $this->runReminders();

        Notification::assertSentOnDemandTimes(SigningDeadlineReminderNotification::class, 1);
        $this->assertSame(0, $booking->fresh()->signing_reminder_stage);
    }

    public function test_only_approved_bookings_are_reminded(): void
    {
        $signed = $this->booking('contract_signed');
        $reviewing = $this->booking('governor_approval');
        $this->travelToDaysBeforeDeadline($signed, 7);

        $this->runReminders();

        Notification::assertSentTimes(SigningDeadlineReminderNotification::class, 0);
        $this->assertNull($signed->fresh()->signing_reminder_stage);
        $this->assertNull($reviewing->fresh()->signing_reminder_stage);
    }

    public function test_correcting_the_kepgub_date_re_arms_the_reminders(): void
    {
        $booking = $this->booking();
        $this->travelToDaysBeforeDeadline($booking, 7);
        $this->runReminders();
        $this->assertSame(7, $booking->fresh()->signing_reminder_stage);

        $booking->kepgubDocument()->update(['tanggal_dokumen' => '2026-06-10']);
        $this->runReminders();
        $this->assertNull($booking->fresh()->signing_reminder_stage);

        $this->travelToDaysBeforeDeadline($booking, 30);
        $this->runReminders();

        $this->assertSame(30, $booking->fresh()->signing_reminder_stage);
    }

    public function test_dry_run_sends_and_stores_nothing(): void
    {
        $booking = $this->booking();
        $this->travelToDaysBeforeDeadline($booking, 7);

        $this->runReminders('--dry-run');

        Notification::assertSentTimes(SigningDeadlineReminderNotification::class, 0);
        $this->assertNull($booking->fresh()->signing_reminder_stage);
    }

    public function test_mail_text_states_the_deadline_and_links_to_the_right_page(): void
    {
        $booking = $this->booking();
        $notification = new SigningDeadlineReminderNotification($booking, 14);

        $applicantMail = $notification->toMail(new AnonymousNotifiable);
        $adminMail = $notification->toMail(User::factory()->create(['role' => 'admin']));

        $this->assertStringContainsString('14 Hari', $applicantMail->subject);
        $this->assertStringContainsString('10 Juni 2026', implode(' ', $applicantMail->introLines));
        $this->assertSame(route('booking.status', $booking->kode_booking), $applicantMail->actionUrl);
        $this->assertStringContainsString('/admin/bookings/', $adminMail->actionUrl);
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'bmd:send-signing-reminders'));

        $this->assertNotNull($event);
        $this->assertSame('0 7 * * *', $event->expression);
    }
}
