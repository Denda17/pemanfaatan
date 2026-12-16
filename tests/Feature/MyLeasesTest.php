<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Services\LeasePaymentSchedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

class MyLeasesTest extends TestCase
{
    use DatabaseTransactions;
    use SettlesFirstPayment;

    private User $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->tenant = User::factory()->create(['role' => 'peminat']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $bookingOverrides
     * @param  array<string, mixed>  $leaseOverrides
     */
    private function lease(string $objectName, array $bookingOverrides = [], array $leaseOverrides = [], ?User $owner = null): AssetPemanfaatan
    {
        $owner ??= $this->tenant;
        $asset = Asset::factory()->create(['nama_objek' => $objectName, 'status_ketersediaan' => 'tersewa']);

        $booking = Booking::create(array_merge([
            'asset_id' => $asset->id,
            'user_id' => $owner->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $owner->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'contract_signed',
            'tanggal_booking' => now()->subDays(30),
        ], $bookingOverrides));

        return AssetPemanfaatan::create(array_merge([
            'asset_id' => $asset->id,
            'booking_id' => $booking->id,
            'user_id' => $owner->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Pemohon Uji',
            'besaran_sewa_tahunan' => 60000000,
            'total_sewa' => 120000000,
            'jangka_waktu_tahun' => 2,
            'mekanisme_pembayaran' => $booking->skema_pembayaran === 'bertahap' ? 'Bertahap' : 'Sekaligus',
            'nomor_perjanjian' => '045/PKS/2026',
            'nomor_kepgub' => '032/Kepgub/2026',
            'tanggal_awal' => '2026-11-01',
            'tanggal_akhir' => '2028-10-31',
            'kategori_status' => 'sewa_aktif',
            'status_perpanjangan' => 'aktif',
        ], $leaseOverrides));
    }

    private function document(Booking $booking, string $kode): BookingDocument
    {
        if ($kode === 'REQ_PERJANJIAN_SEWA') {
            $this->settleFirstPayment($booking);
        }

        return BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', $kode)->firstOrFail()->id,
            'nomor_dokumen' => $kode.'/X',
            'tanggal_dokumen' => now()->toDateString(),
            'tanggal_perjanjian' => $kode === 'REQ_PERJANJIAN_SEWA' ? now()->toDateString() : null,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('lease.my'))->assertRedirect(route('login'));
    }

    public function test_a_tenant_sees_only_their_own_leases(): void
    {
        $this->lease('Gedung Milik Sendiri');
        $this->lease('Gedung Milik Orang Lain', owner: User::factory()->create(['role' => 'peminat']));

        $this->actingAs($this->tenant)->get(route('lease.my'))
            ->assertOk()
            ->assertSee('Gedung Milik Sendiri')
            ->assertDontSee('Gedung Milik Orang Lain');
    }

    public function test_an_old_booking_without_an_account_is_matched_by_email_like_my_bookings(): void
    {
        $lease = $this->lease('Kios Email Cocok', ['user_id' => null, 'email' => $this->tenant->email], ['user_id' => null]);

        $this->assertNull($lease->user_id);
        $this->actingAs($this->tenant)->get(route('lease.my'))->assertSee('Kios Email Cocok');
        $this->actingAs(User::factory()->create(['role' => 'peminat']))->get(route('lease.my'))->assertDontSee('Kios Email Cocok');
    }

    public function test_running_and_ended_leases_are_in_separate_sections_with_status_and_values(): void
    {
        $this->lease('Objek Berjalan');
        $this->lease('Objek Selesai', leaseOverrides: ['tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']);

        $html = $this->actingAs($this->tenant)->get(route('lease.my'))->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'Riwayat Sewa'), strpos($html, 'Objek Berjalan'));
        $this->assertGreaterThan(strpos($html, 'Riwayat Sewa'), strpos($html, 'Objek Selesai'));
        $this->assertStringContainsString('Rp 60.000.000', $html);
        $this->assertStringContainsString('Rp 120.000.000', $html);
        $this->assertStringContainsString('Aktif', $html);
        $this->assertStringContainsString('Berakhir', $html);
    }

    public function test_a_lease_near_its_end_shows_the_notice_and_a_missing_value_is_never_shown_as_zero(): void
    {
        $this->lease('Objek Hampir Selesai', leaseOverrides: ['tanggal_akhir' => '2027-03-01', 'besaran_sewa_tahunan' => null, 'total_sewa' => null]);

        $this->actingAs($this->tenant)->get(route('lease.my'))
            ->assertOk()
            ->assertSee('Akan Berakhir')
            ->assertSee('hubungi UPTD')
            ->assertSee('Belum dicatat petugas')
            ->assertDontSee('Rp 0');
    }

    public function test_imported_leases_have_no_payment_schedule_and_prerequisite_data_is_not_exposed(): void
    {
        $legacy = AssetPemanfaatan::create([
            'asset_id' => Asset::factory()->create(['nama_objek' => 'Objek Impor'])->id,
            'user_id' => $this->tenant->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Mitra Lama',
            'keterangan' => 'Catatan internal petugas',
            'tanggal_awal' => '2026-01-01',
            'tanggal_akhir' => '2028-12-31',
            'kategori_status' => 'sewa_aktif',
        ]);
        $legacy->payments()->create(['termin_ke' => 1, 'nominal_kewajiban' => 1, 'status_pembayaran' => 'lunas', 'catatan' => 'Setoran retribusi sewa diterima di Kasda Jabar via Bank BJB.']);

        $this->actingAs($this->tenant)->get(route('lease.my'))
            ->assertOk()
            ->assertSee('dikelola petugas UPTD')
            ->assertDontSee('Setoran retribusi')
            ->assertDontSee('Catatan internal petugas');
    }

    public function test_leases_still_in_process_are_not_listed(): void
    {
        $this->lease('Objek Dalam Proses', leaseOverrides: ['kategori_status' => 'dalam_proses']);

        $this->actingAs($this->tenant)->get(route('lease.my'))->assertDontSee('Objek Dalam Proses');
    }

    public function test_installment_schedule_shows_status_per_termin_and_due_dates_only_when_set(): void
    {
        $lease = $this->lease('Objek Bertahap', ['skema_pembayaran' => 'bertahap'], ['total_sewa' => 144000000]);
        BookingPayment::create(['booking_id' => $lease->booking_id, 'termin_ke' => 1, 'tahun_ke' => 'Tahun ke-1', 'nominal_kewajiban' => 72000000, 'status_pembayaran' => 'lunas']);
        BookingPayment::create(['booking_id' => $lease->booking_id, 'termin_ke' => 2, 'tahun_ke' => 'Tahun ke-2', 'nominal_kewajiban' => 72000000, 'status_pembayaran' => 'kode_terbit', 'tanggal_jatuh_tempo' => '2027-11-30']);

        $schedule = app(LeasePaymentSchedule::class)->for($lease->fresh(['booking.payments']));

        $this->assertFalse($schedule['managed_by_officer']);
        $this->assertCount(2, $schedule['rows']);
        $this->assertSame('Lunas (Disetor Kasda)', $schedule['rows'][0]['status']);
        $this->assertNull($schedule['rows'][0]['due']);
        $this->assertSame('Kode Bayar Terbit (Siap Dibayar)', $schedule['rows'][1]['status']);
        $this->assertSame('2027-11-30', $schedule['rows'][1]['due']->toDateString());
        $this->assertNull($schedule['note']);

        $this->actingAs($this->tenant)->get(route('lease.my'))->assertSee('30/11/2027')->assertSee('Termin 2');
    }

    public function test_an_unissued_termin_uses_the_annual_value_times_the_factor_and_shows_as_unpaid(): void
    {
        $lease = $this->lease('Objek Termin Belum Ada', ['skema_pembayaran' => 'bertahap']);

        $rows = app(LeasePaymentSchedule::class)->for($lease->fresh(['booking.payments']))['rows'];

        // Sewa 2 tahun bertahap: 60 jt × faktor 120%.
        $this->assertSame(72000000.0, $rows[1]['nominal']);
        $this->assertSame('Belum Dibayar', $rows[1]['status']);
        $this->assertSame('01/11/2027 – 31/10/2028', $rows[1]['period']);
    }

    public function test_an_overridden_total_adds_a_note_so_rows_do_not_silently_disagree(): void
    {
        $lease = $this->lease('Objek Total Beda', ['skema_pembayaran' => 'bertahap'], ['total_sewa' => 110000000]);

        $this->assertStringContainsString('mengikuti PKS', (string) app(LeasePaymentSchedule::class)->for($lease->fresh(['booking.payments']))['note']);
    }

    public function test_one_off_payment_is_settled_only_with_a_verified_proof(): void
    {
        $lease = $this->lease('Objek Sekaligus');
        $builder = app(LeasePaymentSchedule::class);

        $before = $builder->for($lease->fresh(['booking.payments']))['rows'][0];
        $this->assertSame('Belum Dibayar', $before['status']);
        $this->assertSame(120000000.0, $before['nominal']);

        $this->settleFirstPayment($lease->booking);

        $this->assertSame('Lunas', $builder->for($lease->fresh(['booking.payments']))['rows'][0]['status']);
    }

    public function test_download_links_follow_the_document_policy(): void
    {
        $lease = $this->lease('Objek Dokumen');
        $pks = $this->document($lease->booking, 'REQ_PERJANJIAN_SEWA');
        $internal = BookingRequirement::all()->first(fn (BookingRequirement $r) => ! $r->isViewableByApplicant());
        $this->document($lease->booking, $internal->kode);

        $this->actingAs($this->tenant)->get(route('lease.my'))
            ->assertOk()
            ->assertSee(route('booking.documents.download', $pks), false)
            ->assertSee('Unduh PKS')
            ->assertSee(route('booking.status', $lease->booking->kode_booking), false);
    }

    public function test_the_my_leases_menu_shows_when_the_tenant_has_a_lease(): void
    {
        $this->actingAs($this->tenant)->get(route('home'))->assertOk()->assertDontSee(route('lease.my'), false);

        $this->lease('Objek Berjalan');

        $this->actingAs(User::find($this->tenant->id))->get(route('home'))->assertSee(route('lease.my'), false);
    }

    public function test_a_lease_near_its_end_still_counts_as_running_for_the_menu(): void
    {
        $this->lease('Objek Hampir Berakhir', leaseOverrides: ['tanggal_akhir' => '2027-01-15']);

        $this->actingAs($this->tenant)->get(route('home'))->assertSee(route('lease.my'), false);
    }

    public function test_the_menu_stays_visible_after_every_lease_has_ended_so_history_is_reachable(): void
    {
        $this->lease('Objek Selesai', leaseOverrides: ['tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']);

        $this->actingAs($this->tenant)->get(route('home'))->assertOk()->assertSee(route('lease.my'), false);
        $this->actingAs($this->tenant)->get(route('lease.my'))->assertOk()->assertSee('Objek Selesai');
    }

    public function test_the_menu_is_hidden_when_the_only_lease_is_still_in_process(): void
    {
        $this->lease('Objek Diproses', leaseOverrides: ['kategori_status' => 'dalam_proses']);

        $this->actingAs($this->tenant)->get(route('home'))->assertOk()->assertDontSee(route('lease.my'), false);
    }
}
