<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use App\Notifications\BookingStatusChangedNotification;
use App\Notifications\BookingSubmittedNotification;
use App\Notifications\NewBookingAdminNotification;
use App\Notifications\PaymentActionRequiredAdminNotification;
use App\Notifications\PaymentStatusChangedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailNotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private function makeBooking(array $overrides = []): Booking
    {
        $asset = Asset::factory()->create();
        $user = User::factory()->create(['role' => 'peminat']);

        return Booking::create(array_merge([
            'asset_id' => $asset->id,
            'user_id' => $user->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'pemohon.uji@example.test',
            'nomor_whatsapp' => '081111',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'bertahap',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ], $overrides));
    }

    public function test_new_booking_notifies_applicant_and_active_admins_only(): void
    {
        Notification::fake();

        $activeAdmin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $inactiveAdmin = User::factory()->create(['role' => 'admin', 'is_active' => false]);
        $applicant = User::factory()->create(['role' => 'peminat']);

        $this->makeBooking();

        Notification::assertSentOnDemand(BookingSubmittedNotification::class, fn ($n, $channels, AnonymousNotifiable $notifiable) => array_key_exists('pemohon.uji@example.test', $notifiable->routes['mail']));
        Notification::assertSentTo($activeAdmin, NewBookingAdminNotification::class);
        Notification::assertNotSentTo($inactiveAdmin, NewBookingAdminNotification::class);
        Notification::assertNotSentTo($applicant, NewBookingAdminNotification::class);
    }

    public function test_status_change_notifies_applicant_but_unchanged_save_does_not(): void
    {
        $booking = $this->makeBooking();

        Notification::fake();

        $booking->update(['catatan_admin' => 'hanya catatan']);
        Notification::assertNothingSent();

        $booking->update(['status' => 'document_review']);
        Notification::assertSentOnDemand(BookingStatusChangedNotification::class);
    }

    public function test_booking_without_email_does_not_attempt_applicant_mail(): void
    {
        Notification::fake();

        $booking = $this->makeBooking(['email' => null]);
        $booking->update(['status' => 'rejected']);

        Notification::assertNotSentTo(new AnonymousNotifiable, BookingSubmittedNotification::class);
        Notification::assertNotSentTo(new AnonymousNotifiable, BookingStatusChangedNotification::class);
    }

    public function test_payment_code_issued_notifies_applicant_and_code_request_notifies_admins(): void
    {
        $booking = $this->makeBooking();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Notification::fake();

        $payment = BookingPayment::create([
            'booking_id' => $booking->id,
            'termin_ke' => 2,
            'tahun_ke' => 1,
            'nominal_kewajiban' => 1000000,
            'status_pembayaran' => 'kode_diminta',
        ]);

        Notification::assertSentTo($admin, PaymentActionRequiredAdminNotification::class);
        Notification::assertNotSentTo(new AnonymousNotifiable, PaymentStatusChangedNotification::class);

        $payment->update(['status_pembayaran' => 'kode_terbit']);

        Notification::assertSentOnDemand(PaymentStatusChangedNotification::class);
    }

    public function test_status_email_content_has_booking_code_and_no_sensitive_identifiers(): void
    {
        $booking = $this->makeBooking(['nik_atau_nib' => '3273010101010001']);
        $booking->status = 'approved';

        $mail = (new BookingStatusChangedNotification($booking))->toMail(new AnonymousNotifiable);
        $rendered = implode(' ', array_merge($mail->introLines, [$mail->subject]));

        $this->assertStringContainsString($booking->kode_booking, $rendered);
        $this->assertStringNotContainsString('3273010101010001', $rendered);
    }
}
