<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Services\LeasePaymentSchedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Nilai sewa sesuai PKS: diinput petugas pada booking, wajib sebelum PKS ditandatangani,
 * lalu disalin ke kontrak bersama salinan estimasi tarif aset.
 */
class LeaseValueTest extends TestCase
{
    use DatabaseTransactions;
    use SettlesFirstPayment;

    private User $admin;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->applicant = User::factory()->create(['role' => 'peminat']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function approvedBooking(array $overrides = [], ?Asset $asset = null): Booking
    {
        $booking = Booking::create(array_merge([
            'asset_id' => ($asset ?? Asset::factory()->create(['status_ketersediaan' => 'proses_booking', 'estimasi_tarif_tahunan' => 75000000]))->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'nama_instansi' => 'Perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(30),
        ], $overrides));

        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', '032/Kepgub/2026', now()->subDays(10)->toDateString());
        $this->document($booking, 'REQ_PERJANJIAN_SEWA', '045/PKS/2026', now()->toDateString());
        $this->settleFirstPayment($booking);

        return $booking;
    }

    private function document(Booking $booking, string $kode, ?string $number = null, ?string $date = null): void
    {
        if ($kode === 'REQ_PERJANJIAN_SEWA') {
            $this->settleFirstPayment($booking);
        }

        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', $kode)->firstOrFail()->id,
            'nomor_dokumen' => $number,
            'tanggal_dokumen' => $date,
            'tanggal_perjanjian' => $kode === 'REQ_PERJANJIAN_SEWA' ? $date : null,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);
    }

    private function edit(Booking $booking): Testable
    {
        return Livewire::actingAs($this->admin)->test(EditBooking::class, ['record' => $booking->id]);
    }

    public function test_signing_is_blocked_until_the_pks_value_is_filled(): void
    {
        $booking = $this->approvedBooking();

        $reason = (string) $booking->transitionBlockReason('contract_signed');
        $this->assertStringContainsString('Nilai sewa sesuai PKS belum diisi', $reason);
        $this->assertStringContainsString('halaman Edit permohonan', $reason, 'pesan harus menunjukkan tempat mengisi');

        $booking->nilai_sewa_tahunan = 0;
        $this->assertNotNull($booking->transitionBlockReason('contract_signed'));

        $booking->nilai_sewa_tahunan = 60000000;
        $this->assertNull($booking->transitionBlockReason('contract_signed'));
    }

    public function test_value_and_status_can_be_saved_in_the_same_submit(): void
    {
        $booking = $this->approvedBooking();

        $this->edit($booking)->fillForm(['status' => 'contract_signed'])->call('save');
        $this->assertSame('approved', $booking->fresh()->status);

        $this->edit($booking)->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 60000000])->call('save');

        $this->assertSame('contract_signed', $booking->fresh()->status);
        $this->assertEquals(60000000, $booking->fresh()->nilai_sewa_tahunan);
    }

    public function test_the_lease_receives_the_value_total_and_tariff_snapshot(): void
    {
        $booking = $this->approvedBooking();

        $this->edit($booking)->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 60000000])->call('save');

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();
        $this->assertEquals(60000000, $lease->besaran_sewa_tahunan);
        $this->assertEquals(120000000, $lease->total_sewa, 'default: nilai per tahun × durasi');
        $this->assertEquals(75000000, $lease->estimasi_tarif_tahunan_saat_pks);
        $this->assertStringNotContainsString('belum ditetapkan', (string) $lease->keterangan);
    }

    public function test_an_explicit_total_overrides_the_default_calculation(): void
    {
        $booking = $this->approvedBooking();

        $this->edit($booking)
            ->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 60000000, 'total_nilai_sewa' => 110000000])
            ->call('save');

        $this->assertEquals(110000000, AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail()->total_sewa);
    }

    public function test_entering_the_annual_value_fills_the_total_automatically(): void
    {
        $booking = $this->approvedBooking();

        $this->edit($booking)
            ->fillForm(['nilai_sewa_tahunan' => 60000000])
            ->assertFormSet(['total_nilai_sewa' => 120000000.0]);
    }

    public function test_the_snapshot_does_not_follow_later_tariff_changes(): void
    {
        $booking = $this->approvedBooking();
        $this->edit($booking)->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 60000000])->call('save');

        $booking->asset->update(['estimasi_tarif_tahunan' => 999000000]);

        $this->assertEquals(75000000, AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail()->estimasi_tarif_tahunan_saat_pks);
    }

    public function test_the_estimate_for_a_multi_unit_booking_sums_only_the_selected_units(): void
    {
        $asset = Asset::factory()->create(['tipe_aset' => 'kompleks_multi_unit', 'status_ketersediaan' => 'proses_booking', 'estimasi_tarif_tahunan' => null]);
        [$a, $b, $c] = collect([10000000, 20000000, 40000000])->map(fn (int $tariff, int $i) => AssetUnit::create([
            'asset_id' => $asset->id,
            'nomor_unit' => 'U'.$i,
            'blok' => 'U',
            'kategori_zona' => 'basic',
            'kategori_label' => 'Basic',
            'tarif_tahunan' => $tariff,
            'status_ketersediaan' => 'proses_booking',
        ]))->all();

        $booking = $this->approvedBooking(['asset_unit_id' => $a->id, 'selected_unit_ids' => [$a->id, $b->id]], $asset);

        $this->assertEquals(30000000, $booking->estimatedAnnualTariff());
        $this->assertNotSame($c->id, $a->id);
    }

    public function test_the_estimate_is_null_when_the_asset_has_no_tariff(): void
    {
        $asset = Asset::factory()->create(['estimasi_tarif_tahunan' => null]);

        $this->assertNull($this->approvedBooking([], $asset)->estimatedAnnualTariff());
    }

    public function test_the_value_section_is_hidden_early_and_locked_after_signing(): void
    {
        $early = $this->approvedBooking(['status' => 'document_review']);
        $this->edit($early)->assertFormFieldIsHidden('nilai_sewa_tahunan');

        $booking = $this->approvedBooking();
        $this->edit($booking)->assertFormFieldIsVisible('nilai_sewa_tahunan')->assertFormFieldIsEnabled('nilai_sewa_tahunan');

        $this->edit($booking)->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 60000000])->call('save');
        $this->edit($booking)->assertFormFieldIsDisabled('nilai_sewa_tahunan')->assertFormFieldIsDisabled('total_nilai_sewa');
    }

    public function test_kasda_generator_skips_leases_issued_from_bookings(): void
    {
        $booking = $this->approvedBooking();
        $this->edit($booking)->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 60000000])->call('save');
        $appLease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();

        $legacy = AssetPemanfaatan::create([
            'asset_id' => Asset::factory()->create()->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Mitra Lama',
            'besaran_sewa_tahunan' => 50000000,
            'jangka_waktu_tahun' => 2,
            'tanggal_awal' => now()->subYears(3)->toDateString(),
            'tanggal_akhir' => now()->addYear()->toDateString(),
            'kategori_status' => 'sewa_aktif',
            'status_perpanjangan' => 'aktif',
        ]);

        $this->artisan('bmd:generate-kasda-payments')->assertSuccessful();

        $this->assertSame(0, $appLease->payments()->count(), 'pembayaran kontrak hasil aplikasi ada di booking_payments');
        $this->assertGreaterThan(0, $legacy->payments()->count());
    }

    public function test_the_adjustment_factor_follows_the_payment_scheme_and_duration(): void
    {
        $expected = [2 => 1.20, 3 => 1.25, 4 => 1.30, 5 => 1.35, 6 => 1.40, 7 => 1.45, 8 => 1.50, 9 => 1.55, 10 => 1.60];

        foreach ($expected as $years => $factor) {
            $this->assertEquals($factor, Booking::paymentAdjustmentFactor('bertahap', $years), "bertahap {$years} tahun");
            $this->assertEquals(1.0, Booking::paymentAdjustmentFactor('sekaligus', $years), "sekaligus {$years} tahun");
        }

        $this->assertEquals(1.0, Booking::paymentAdjustmentFactor('bertahap', 1));
    }

    public function test_three_year_installments_cost_125_percent_per_year_and_375_million_in_total(): void
    {
        $installment = $this->approvedBooking(['skema_pembayaran' => 'bertahap', 'durasi_sewa_tahun' => 3]);
        $lumpSum = $this->approvedBooking(['skema_pembayaran' => 'sekaligus', 'durasi_sewa_tahun' => 3]);

        $this->assertSame(125000000.0, $installment->installmentAmount(100000000));
        $this->assertSame(375000000.0, $installment->contractTotalValue(100000000));
        $this->assertNull($lumpSum->installmentAmount(100000000));
        $this->assertSame(300000000.0, $lumpSum->contractTotalValue(100000000));
    }

    public function test_the_installment_booking_form_fills_the_total_with_the_factor_and_the_lease_follows(): void
    {
        $booking = $this->approvedBooking(['skema_pembayaran' => 'bertahap', 'durasi_sewa_tahun' => 3]);

        $this->edit($booking)
            ->fillForm(['nilai_sewa_tahunan' => 100000000])
            ->assertFormSet(['total_nilai_sewa' => 375000000.0]);

        // Skema bertahap: Termin 1 harus sudah lunas sebelum PKS ditandatangani.
        BookingPayment::updateOrCreate(['booking_id' => $booking->id, 'termin_ke' => 1], ['tahun_ke' => 'Tahun ke-1', 'nominal_kewajiban' => 125000000, 'status_pembayaran' => 'lunas']);

        $this->edit($booking)->fillForm(['status' => 'contract_signed', 'nilai_sewa_tahunan' => 100000000])->call('save');

        $lease = $booking->fresh()->contract;
        $this->assertEquals(100000000, $lease->besaran_sewa_tahunan);
        $this->assertEquals(375000000, $lease->total_sewa);

        $schedule = app(LeasePaymentSchedule::class)->for($lease->fresh(['booking.payments']));
        $this->assertEquals(1.25, $schedule['factor']);
        $this->assertSame(125000000.0, $schedule['rows'][0]['nominal']);
        $this->assertNull($schedule['note']);
    }

    public function test_the_catalog_page_explains_and_simulates_the_installment_factor(): void
    {
        $asset = Asset::factory()->create(['estimasi_tarif_tahunan' => 100000000]);

        $this->actingAs($this->applicant)->get(route('catalog.show', $asset->slug))
            ->assertOk()
            ->assertSee('hasil-bertahap-box', false)
            ->assertSee('sewa 2 tahun 120%')
            ->assertSee('"3":1.25', false);
    }
}
