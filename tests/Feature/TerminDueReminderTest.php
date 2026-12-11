<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use App\Notifications\TerminDueReminderNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TerminDueReminderTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-11-01 08:00:00');
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function payment(int $daysUntilDue, string $status = 'menunggu_pembayaran', string $bookingStatus = 'contract_signed', int $termin = 2): BookingPayment
    {
        $owner = User::factory()->create(['role' => 'peminat']);

        $booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $owner->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $owner->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'bertahap',
            'status' => $bookingStatus,
            'tanggal_booking' => now(),
        ]);

        return BookingPayment::create([
            'booking_id' => $booking->id,
            'termin_ke' => $termin,
            'tahun_ke' => $termin,
            'nominal_kewajiban' => 12500000,
            'status_pembayaran' => $status,
            'tanggal_jatuh_tempo' => now()->startOfDay()->addDays($daysUntilDue),
        ]);
    }

    private function runReminders(string ...$options): void
    {
        $this->artisan('bmd:send-termin-reminders', array_fill_keys($options, true))->assertSuccessful();
    }

    public function test_h30_reminder_sent_once_with_link_to_payment_section(): void
    {
        $payment = $this->payment(BookingPayment::CODE_REQUEST_WINDOW_DAYS);

        $this->runReminders();
        $this->runReminders();

        Notification::assertSentTo(
            new AnonymousNotifiable,
            TerminDueReminderNotification::class,
            function (TerminDueReminderNotification $n, array $channels, AnonymousNotifiable $notifiable) use ($payment): bool {
                $mail = $n->toMail($notifiable);

                return $mail->actionText === 'Minta Kode Billing'
                    && str_contains($mail->actionUrl, route('booking.status', $payment->booking->kode_booking))
                    && str_contains($mail->actionUrl, 'fokus=pembayaran-sewa')
                    && str_ends_with($mail->actionUrl, '#pembayaran-sewa');
            }
        );
        Notification::assertSentTimes(TerminDueReminderNotification::class, 1);
        $this->assertSame(30, $payment->fresh()->reminder_stage);
    }

    public function test_h30_boundary_matches_when_code_request_button_opens(): void
    {
        $payment = $this->payment(BookingPayment::CODE_REQUEST_WINDOW_DAYS);

        $this->assertTrue(today()->gte($payment->codeRequestOpensOn()));
    }

    public function test_h7_sends_a_second_reminder_after_h30(): void
    {
        $payment = $this->payment(30);

        $this->runReminders();
        Carbon::setTestNow(now()->addDays(23));
        $this->runReminders();

        Notification::assertSentTimes(TerminDueReminderNotification::class, 2);
        $this->assertSame(7, $payment->fresh()->reminder_stage);
    }

    public function test_requested_code_changes_wording_and_button(): void
    {
        $payment = $this->payment(7, 'kode_diminta');

        $this->runReminders();

        Notification::assertSentTo(new AnonymousNotifiable, TerminDueReminderNotification::class, function (TerminDueReminderNotification $n, array $channels, AnonymousNotifiable $notifiable): bool {
            return $n->toMail($notifiable)->actionText === 'Buka Halaman Pembayaran';
        });
        $this->assertSame(7, $payment->fresh()->reminder_stage);
    }

    public function test_nothing_sent_when_due_date_is_beyond_window(): void
    {
        $this->payment(31);

        $this->runReminders();

        Notification::assertSentTimes(TerminDueReminderNotification::class, 0);
    }

    public function test_skips_settled_pending_termin_one_overdue_and_closed_booking(): void
    {
        $this->payment(5, 'lunas');
        $this->payment(5, 'pending_verifikasi');
        $this->payment(5, 'menunggu_pembayaran', 'contract_signed', 1);
        $this->payment(-1);
        $this->payment(5, 'menunggu_pembayaran', 'cancelled');

        $this->runReminders();

        Notification::assertSentTimes(TerminDueReminderNotification::class, 0);
    }

    public function test_moving_due_date_far_out_resets_stage_so_reminder_can_fire_again(): void
    {
        $payment = $this->payment(30);
        $this->runReminders();
        $this->assertSame(30, $payment->fresh()->reminder_stage);

        $payment->update(['tanggal_jatuh_tempo' => now()->startOfDay()->addDays(90)]);
        $this->runReminders();
        $this->assertNull($payment->fresh()->reminder_stage);

        $payment->update(['tanggal_jatuh_tempo' => now()->startOfDay()->addDays(20)]);
        $this->runReminders();

        Notification::assertSentTimes(TerminDueReminderNotification::class, 2);
    }

    public function test_dry_run_sends_and_stores_nothing(): void
    {
        $payment = $this->payment(7);

        $this->runReminders('--dry-run');

        Notification::assertSentTimes(TerminDueReminderNotification::class, 0);
        $this->assertNull($payment->fresh()->reminder_stage);
    }

    public function test_status_page_with_focus_param_renders_for_owner(): void
    {
        $payment = $this->payment(7);
        $owner = $payment->booking->user;

        $this->actingAs($owner)
            ->get(route('booking.status', ['kode' => $payment->booking->kode_booking, 'fokus' => 'pembayaran-sewa']))
            ->assertOk()
            ->assertSee('id="pembayaran-sewa"', false);
    }

    public function test_guest_is_redirected_to_login_and_cannot_see_status(): void
    {
        $payment = $this->payment(7);

        $this->get(route('booking.status', $payment->booking->kode_booking))->assertRedirect();
    }
}
