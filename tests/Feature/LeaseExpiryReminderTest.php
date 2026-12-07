<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\LeaseExpiryReminderNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LeaseExpiryReminderTest extends TestCase
{
    use DatabaseTransactions;

    private User $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->tenant = User::factory()->create(['role' => 'peminat', 'email' => 'penyewa-pengingat@example.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function lease(array $overrides = []): AssetPemanfaatan
    {
        return AssetPemanfaatan::create(array_merge([
            'asset_id' => Asset::factory()->create()->id,
            'user_id' => $this->tenant->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Penyewa Pengingat',
            'tanggal_awal' => '2026-01-01',
            'tanggal_akhir' => '2027-03-01',
            'kategori_status' => 'sewa_aktif',
            'status_perpanjangan' => 'aktif',
        ], $overrides));
    }

    private function runCheck(string ...$options): void
    {
        $this->artisan('bmd:check-expiring-leases', array_fill_keys($options, true))->assertSuccessful();
    }

    private function assertSentTo(string $email, int $times): void
    {
        Notification::assertSentOnDemandTimes(LeaseExpiryReminderNotification::class, $times);
        Notification::assertSentOnDemand(LeaseExpiryReminderNotification::class, fn ($n, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) !== null
            && array_key_exists($email, (array) $notifiable->routes['mail']));
    }

    public function test_the_tenant_is_reminded_once_and_the_end_date_is_recorded(): void
    {
        $lease = $this->lease();

        $this->runCheck();
        $this->runCheck();

        $this->assertSentTo('penyewa-pengingat@example.test', 1);
        $this->assertSame('2027-03-01', $lease->fresh()->pengingat_jatuh_tempo_untuk->toDateString());
    }

    public function test_a_lease_already_flagged_by_an_earlier_run_or_import_is_still_reminded(): void
    {
        $this->lease(['status_perpanjangan' => 'peringatan_jatuh_tempo']);

        $this->runCheck();

        $this->assertSentTo('penyewa-pengingat@example.test', 1);
    }

    public function test_a_new_end_date_after_renewal_re_arms_the_reminder(): void
    {
        $lease = $this->lease();
        $this->runCheck();

        $lease->update(['tanggal_akhir' => '2027-05-01']);
        $this->runCheck();

        $this->assertSentTo('penyewa-pengingat@example.test', 2);
        $this->assertSame('2027-05-01', $lease->fresh()->pengingat_jatuh_tempo_untuk->toDateString());
    }

    public function test_the_reminder_starts_on_the_same_day_the_report_status_turns_to_ending_soon(): void
    {
        $edge = $this->lease(['tanggal_akhir' => '2027-06-07']);
        $beyond = $this->lease(['tanggal_akhir' => '2027-06-08', 'user_id' => User::factory()->create(['role' => 'peminat', 'email' => 'jauh@example.test'])->id]);

        $this->runCheck();

        $this->assertSame('akan_berakhir', $edge->fresh()->status_laporan);
        $this->assertSame('aktif', $beyond->fresh()->status_laporan);
        $this->assertSentTo('penyewa-pengingat@example.test', 1);
    }

    public function test_the_booking_email_is_used_when_the_lease_has_no_account(): void
    {
        $lease = $this->lease(['user_id' => null]);
        $booking = Booking::create([
            'asset_id' => $lease->asset_id,
            'nama_pemohon' => 'Pemohon Tanpa Akun',
            'email' => 'dari-booking@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'contract_signed',
            'tanggal_booking' => now()->subDays(30),
        ]);
        $lease->update(['booking_id' => $booking->id]);

        $this->runCheck();

        $this->assertSentTo('dari-booking@example.test', 1);
    }

    public function test_leases_without_email_or_not_running_or_extended_are_skipped(): void
    {
        $noEmail = $this->lease(['user_id' => null]);
        $this->lease(['kategori_status' => 'berakhir']);
        $this->lease(['kategori_status' => 'dalam_proses']);
        $this->lease(['status_perpanjangan' => 'diperpanjang']);
        $this->lease(['tanggal_akhir' => '2026-12-01']);
        $this->lease(['tanggal_akhir' => '2029-01-01']);

        $this->runCheck();

        Notification::assertSentOnDemandTimes(LeaseExpiryReminderNotification::class, 0);
        $this->assertNull($noEmail->fresh()->pengingat_jatuh_tempo_untuk);
    }

    public function test_dry_run_neither_sends_nor_records(): void
    {
        $lease = $this->lease();

        $this->runCheck('--dry-run');

        Notification::assertSentOnDemandTimes(LeaseExpiryReminderNotification::class, 0);
        $this->assertNull($lease->fresh()->pengingat_jatuh_tempo_untuk);
    }

    public function test_the_email_names_the_object_and_end_date_and_links_to_my_leases(): void
    {
        $lease = $this->lease();
        $lease->asset->update(['nama_objek' => 'Gedung Contoh Pengingat']);

        $mail = (new LeaseExpiryReminderNotification($lease->fresh('asset')))->toMail(new AnonymousNotifiable);

        $this->assertStringContainsString('Gedung Contoh Pengingat', $mail->subject);
        $this->assertStringContainsString('1 Maret 2027', implode(' ', $mail->introLines));
        $this->assertSame(route('lease.my'), $mail->actionUrl);
    }
}
