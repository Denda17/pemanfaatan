<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Services\ContractIssuanceService;
use App\Services\LeasePaymentSchedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

class InstallmentScheduleTest extends TestCase
{
    use DatabaseTransactions;
    use SettlesFirstPayment;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->applicant = User::factory()->create(['role' => 'peminat']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function booking(string $skema = 'bertahap', int $durasi = 3, string $tanggalPerjanjian = '2026-12-08'): Booking
    {
        $booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'nama_instansi' => 'Perorangan',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => $durasi,
            'skema_pembayaran' => $skema,
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(30),
        ]);

        $this->settleFirstPayment($booking);
        $this->pks($booking, $tanggalPerjanjian);

        return $booking;
    }

    private function pks(Booking $booking, string $tanggal): BookingDocument
    {
        return BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_PERJANJIAN_SEWA')->firstOrFail()->id,
            'nomor_dokumen' => '045/PKS/2026',
            'tanggal_dokumen' => $tanggal,
            'tanggal_perjanjian' => $tanggal,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);
    }

    private function issue(Booking $booking): void
    {
        app(ContractIssuanceService::class)->issueFromBooking($booking->fresh());
    }

    private function payment(Booking $booking, int $termin): BookingPayment
    {
        return BookingPayment::where('booking_id', $booking->id)->where('termin_ke', $termin)->firstOrFail();
    }

    public function test_due_date_helper_follows_the_agreement_anniversary_minus_one_day(): void
    {
        $date = Carbon::parse('2026-12-08');

        $this->assertSame('2027-12-07', BookingPayment::dueDateForTermin($date, 2)->toDateString());
        $this->assertSame('2028-12-07', BookingPayment::dueDateForTermin($date, 3)->toDateString());
        // 29 Februari: tahun non-kabisat jatuh ke 28 Feb, lalu dikurangi satu hari.
        $leap = Carbon::parse('2028-02-29');
        $this->assertSame('2029-02-27', BookingPayment::dueDateForTermin($leap, 2)->toDateString());
        $this->assertSame('2032-02-28', BookingPayment::dueDateForTermin($leap, 5)->toDateString());
        // Akhir bulan tidak meluber ke bulan berikutnya.
        $this->assertSame('2027-01-30', BookingPayment::dueDateForTermin(Carbon::parse('2026-01-31'), 2)->toDateString());
        $this->assertSame('2027-09-29', BookingPayment::dueDateForTermin(Carbon::parse('2026-09-30'), 2)->toDateString());
    }

    public function test_issuing_the_contract_creates_scheduled_rows_once(): void
    {
        $booking = $this->booking();

        $this->issue($booking);
        $this->issue($booking);

        $this->assertSame(1, BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 2)->count());
        $two = $this->payment($booking, 2);
        $three = $this->payment($booking, 3);

        $this->assertSame('2027-12-07', $two->tanggal_jatuh_tempo->toDateString());
        $this->assertSame('2028-12-07', $three->tanggal_jatuh_tempo->toDateString());
        $this->assertSame('Tahun ke-2', $two->tahun_ke);
        $this->assertSame(BookingPayment::STATUS_SCHEDULED, $two->status_pembayaran);
        $this->assertEqualsWithDelta(60000000 * 1.25, (float) $two->nominal_kewajiban, 0.01);
        $this->assertSame(3, BookingPayment::where('booking_id', $booking->id)->count());
    }

    public function test_sekaligus_and_one_year_bertahap_create_no_extra_rows(): void
    {
        $sekaligus = $this->booking('sekaligus', 3);
        $this->issue($sekaligus);
        $this->assertSame(1, BookingPayment::where('booking_id', $sekaligus->id)->count());

        $oneYear = $this->booking('bertahap', 1);
        $this->issue($oneYear);
        $this->assertSame(1, BookingPayment::where('booking_id', $oneYear->id)->count());
    }

    public function test_editing_the_agreement_date_recalculates_only_scheduled_rows(): void
    {
        $booking = $this->booking();
        $this->issue($booking);
        $booking->refresh()->update(['status' => 'contract_signed']);

        $this->payment($booking, 3)->update([
            'kode_pembayaran' => 'BILL-3',
            'status_pembayaran' => 'kode_terbit',
        ]);

        $booking->pksDocument()->update(['tanggal_perjanjian' => '2026-12-20']);
        $booking->pksDocument()->refresh();

        $this->assertSame('2027-12-19', $this->payment($booking, 2)->tanggal_jatuh_tempo->toDateString());
        $this->assertSame('2028-12-07', $this->payment($booking, 3)->tanggal_jatuh_tempo->toDateString());

        $this->payment($booking, 2)->update(['status_pembayaran' => 'lunas']);
        $booking->pksDocument()->update(['tanggal_perjanjian' => '2026-12-25']);
        $this->assertSame('2027-12-19', $this->payment($booking, 2)->tanggal_jatuh_tempo->toDateString());
    }

    public function test_code_request_outside_window_is_rejected_and_inside_keeps_amount_and_due_date(): void
    {
        $booking = $this->booking();
        $this->issue($booking);
        $booking->refresh()->update(['status' => 'contract_signed']);
        $payment = $this->payment($booking, 2);

        Carbon::setTestNow('2027-10-01');
        $this->actingAs($this->applicant, 'web')
            ->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => 2])
            ->assertSessionHas('error', 'Kode billing Termin ke-2 dapat diminta mulai 07 November 2027.');
        $this->assertSame(BookingPayment::STATUS_SCHEDULED, $payment->fresh()->status_pembayaran);

        Carbon::setTestNow('2027-11-07');
        $this->actingAs($this->applicant, 'web')
            ->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => 2])
            ->assertSessionHas('success');

        $fresh = $payment->fresh();
        $this->assertSame('kode_diminta', $fresh->status_pembayaran);
        $this->assertSame('2027-12-07', $fresh->tanggal_jatuh_tempo->toDateString());
        $this->assertEqualsWithDelta(75000000, (float) $fresh->nominal_kewajiban, 0.01);
    }

    public function test_admin_issue_code_form_is_prefilled_and_editable(): void
    {
        $booking = $this->booking();
        $this->issue($booking);
        $payment = $this->payment($booking, 2);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Livewire::actingAs($admin)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->mountTableAction('terbitkan_kode_bayar', $payment)
            ->assertTableActionDataSet([
                'tanggal_jatuh_tempo' => '2027-12-07',
                'nominal_kewajiban' => 75000000,
            ])
            ->setTableActionData([
                'kode_pembayaran' => 'BILL-2',
                'tanggal_jatuh_tempo' => '2027-12-10',
                'nominal_kewajiban' => 70000000,
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $fresh = $payment->fresh();
        $this->assertSame('kode_terbit', $fresh->status_pembayaran);
        $this->assertSame('2027-12-10', $fresh->tanggal_jatuh_tempo->toDateString());
        $this->assertEqualsWithDelta(70000000, (float) $fresh->nominal_kewajiban, 0.01);
    }

    public function test_applicant_status_page_shows_scheduled_row_with_request_date(): void
    {
        $booking = $this->booking();
        $this->issue($booking);
        $booking->refresh()->update(['status' => 'contract_signed']);

        Carbon::setTestNow('2027-01-15');
        $this->actingAs($this->applicant, 'web')
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('Dapat diminta mulai 07 November 2027')
            ->assertSee('07 Des 2027');
    }

    public function test_adjustment_factor_is_frozen_on_the_lease_and_used_by_displays(): void
    {
        $booking = $this->booking('bertahap', 3);
        $this->issue($booking);

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();
        $this->assertEquals(1.25, (float) $lease->faktor_penyesuaian);
        $this->assertEquals(75000000, $lease->bayar_per_tahun);

        // Simulasi tabel faktor berubah di masa depan: kontrak lama tetap memakai faktor yang dibekukan.
        $lease->forceFill(['faktor_penyesuaian' => 1.30, 'total_sewa' => 60000000 * 3 * 1.30])->save();
        $lease->refresh();

        $this->assertEquals(78000000, $lease->bayar_per_tahun);

        $schedule = app(LeasePaymentSchedule::class)->for($lease);
        $this->assertSame(1.30, $schedule['factor']);
        $this->assertNull($schedule['note']);
    }

    public function test_lease_without_a_frozen_factor_falls_back_to_the_current_table(): void
    {
        $booking = $this->booking('bertahap', 3);
        $this->issue($booking);

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();
        $lease->forceFill(['faktor_penyesuaian' => null])->save();

        $this->assertEquals(75000000, $lease->fresh()->bayar_per_tahun);
    }
}
