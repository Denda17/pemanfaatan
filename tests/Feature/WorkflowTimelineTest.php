<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\DocumentsRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

class WorkflowTimelineTest extends TestCase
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

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function booking(string $status, string $scheme = 'sekaligus', ?Asset $asset = null): Booking
    {
        return Booking::create([
            'asset_id' => ($asset ?? Asset::factory()->create(['status_ketersediaan' => 'proses_booking']))->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'nik' => '3273010101900001',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => $scheme,
            'nilai_sewa_tahunan' => 60000000,
            'status' => $status,
            'tanggal_booking' => now()->subDays(30),
        ]);
    }

    private function document(Booking $booking, string $kode, string $status = 'verified', ?string $number = null, ?string $date = null): BookingDocument
    {
        if ($kode === 'REQ_PERJANJIAN_SEWA') {
            $this->settleFirstPayment($booking);
        }

        return BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', $kode)->firstOrFail()->id,
            'nomor_dokumen' => $number,
            'tanggal_dokumen' => $date,
            'tanggal_perjanjian' => $kode === 'REQ_PERJANJIAN_SEWA' ? $date : null,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => $status,
        ]);
    }

    private function save(Booking $booking, string $status): void
    {
        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => $status])
            ->call('save');
    }

    public function test_follow_up_status_is_gone_and_approval_cannot_be_skipped(): void
    {
        $this->assertArrayNotHasKey('contacted', Booking::ADMIN_STATUS_TRANSITIONS);
        $this->assertNotContains('contacted', Booking::ADMIN_STATUS_TRANSITIONS['pending']);
        $this->assertNotContains('approved', Booking::ADMIN_STATUS_TRANSITIONS['document_review']);
        $this->assertNotContains('approved', Booking::ADMIN_STATUS_TRANSITIONS['field_survey']);
        $this->assertNotContains('governor_approval', Booking::ADMIN_STATUS_TRANSITIONS['field_survey']);
        $this->assertSame(['negotiation', 'approved', 'rejected'], Booking::ADMIN_STATUS_TRANSITIONS['governor_approval']);
    }

    public function test_approved_requires_a_verified_kepgub_with_number_and_signing_date(): void
    {
        $booking = $this->booking('governor_approval');

        $this->save($booking, 'approved');
        $this->assertSame('governor_approval', $booking->fresh()->status, 'tanpa dokumen Kepgub');

        $doc = $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'pending', '032/Kepgub/2026', now()->subDays(5)->toDateString());
        $this->save($booking, 'approved');
        $this->assertSame('governor_approval', $booking->fresh()->status, 'Kepgub belum terverifikasi');

        $doc->update(['status_verifikasi' => 'verified', 'nomor_dokumen' => null]);
        $this->save($booking, 'approved');
        $this->assertSame('governor_approval', $booking->fresh()->status, 'nomor kosong');

        $doc->update(['nomor_dokumen' => '032/Kepgub/2026']);
        $this->save($booking, 'approved');
        $this->assertSame('approved', $booking->fresh()->status);
    }

    #[DataProvider('contractSigningScenarios')]
    public function test_contract_signing_requires_pks_payment_and_an_unlapsed_deadline(string $scheme, bool $pks, bool $paid, int $kepgubDaysAgo, bool $allowed): void
    {
        $booking = $this->booking('approved', $scheme);
        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'verified', '032/Kepgub/2026', now()->subDays($kepgubDaysAgo)->toDateString());

        if ($pks) {
            $this->document($booking, 'REQ_PERJANJIAN_SEWA', 'verified', '045/PKS/2026', now()->toDateString());
        }

        // Model menolak PKS sebelum lunas: helper melunasi dulu, lalu skenario "belum lunas" mengembalikan statusnya.
        if ($paid) {
            $this->settleFirstPayment($booking);
        } elseif ($pks) {
            $booking->payments()->where('termin_ke', 1)->update(['status_pembayaran' => 'pending_verifikasi']);
        }

        $this->save($booking, 'contract_signed');

        $this->assertSame($allowed ? 'contract_signed' : 'approved', $booking->fresh()->status);
    }

    /**
     * @return array<string, array{string, bool, bool, int, bool}>
     */
    public static function contractSigningScenarios(): array
    {
        return [
            'sekaligus lengkap' => ['sekaligus', true, true, 10, true],
            'bertahap termin 1 lunas' => ['bertahap', true, true, 10, true],
            'PKS belum terverifikasi' => ['sekaligus', false, true, 10, false],
            'sekaligus belum bayar' => ['sekaligus', true, false, 10, false],
            'bertahap belum lunas' => ['bertahap', true, false, 10, false],
            'lewat 3 bulan sejak Kepgub' => ['sekaligus', true, true, 100, false],
        ];
    }

    public function test_signing_deadline_is_three_months_from_kepgub_signing_date_not_upload_date(): void
    {
        Carbon::setTestNow('2027-02-10 09:00:00');
        $booking = $this->booking('approved');
        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'verified', '032/Kepgub/2026', '2026-11-30');

        $deadline = $booking->signingDeadline();

        $this->assertSame('2027-02-28', $deadline->toDateString(), 'akhir bulan tidak meluber (addMonthsNoOverflow)');
        $this->assertFalse($booking->isSigningDeadlineLapsed());

        Carbon::setTestNow('2027-03-01 00:30:00');
        $this->assertTrue($booking->isSigningDeadlineLapsed());
    }

    public function test_no_deadline_without_kepgub_date(): void
    {
        $booking = $this->booking('field_survey');

        $this->assertNull($booking->signingDeadline());
        $this->assertFalse($booking->isSigningDeadlineLapsed());
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function stepScenarios(): array
    {
        return [
            'pending' => ['pending', 1, 1],
            'verifikasi berkas' => ['document_review', 2, 2],
            'beauty contest' => ['beauty_contest', 2, 2],
            'survei' => ['field_survey', 3, 3],
            'negosiasi' => ['negotiation', 4, 4],
            'persetujuan gubernur' => ['governor_approval', 5, 5],
            'disetujui belum bayar' => ['approved', 6, 6],
        ];
    }

    #[DataProvider('stepScenarios')]
    public function test_timeline_marks_the_active_step_and_completes_earlier_ones(string $status, int $expectedStep, int $activeStep): void
    {
        $steps = $this->booking($status)->timelineSteps();

        $this->assertCount(7, $steps);
        $this->assertSame($expectedStep, $this->booking($status)->status_step);
        $this->assertSame([$activeStep], array_values(array_column(array_filter($steps, fn ($s) => $s['active']), 'step')));
        $this->assertCount($activeStep === 1 ? 1 : $activeStep - 1, array_filter($steps, fn ($s) => $s['completed']));
    }

    public function test_paid_approved_booking_moves_to_signing_step_and_signed_completes_everything(): void
    {
        $booking = $this->booking('approved');
        $this->assertSame(6, $booking->status_step);

        $this->settleFirstPayment($booking);
        $this->assertSame(7, $booking->fresh()->status_step);

        $booking->update(['status' => 'contract_signed']);
        $steps = $booking->fresh()->timelineSteps();
        $this->assertCount(7, array_filter($steps, fn ($s) => $s['completed']));
    }

    public function test_rejected_booking_has_no_active_step(): void
    {
        $steps = $this->booking('rejected')->timelineSteps();

        $this->assertSame([], array_filter($steps, fn ($s) => $s['active']));
        $this->assertCount(1, array_filter($steps, fn ($s) => $s['completed']));
    }

    public function test_portal_shows_new_timeline_with_signing_deadline_and_no_whatsapp_follow_up(): void
    {
        $booking = $this->booking('approved');
        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'verified', '032/Kepgub/2026', now()->subDays(10)->toDateString());
        $deadline = now()->subDays(10)->addMonthsNoOverflow(3)->locale('id')->translatedFormat('j F Y');

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('Persetujuan Gubernur')
            ->assertSee('Pembayaran Uang Sewa')
            ->assertSee('Lunasi dan tandatangani PKS sebelum '.$deadline)
            ->assertDontSee('Follow-up UPTD via WA')
            ->assertDontSee('Persetujuan Pengelola Barang');
    }

    public function test_governor_approval_booking_survives_the_deadline_scheduler_and_keeps_its_asset(): void
    {
        $asset = Asset::factory()->create([
            'status_ketersediaan' => 'proses_booking',
            'booking_opened_at' => now()->subDays(10),
            'booking_deadline_at' => now()->subDays(3),
        ]);
        $booking = $this->booking('governor_approval', 'sekaligus', $asset);

        foreach (['REQ_SURAT_PERMOHONAN', 'REQ_SURAT_PERNYATAAN', 'REQ_KTP', 'REQ_NPWP'] as $kode) {
            $this->document($booking, $kode, 'verified');
        }

        $this->artisan('bmd:check-booking-deadlines')->assertSuccessful();

        $this->assertSame('governor_approval', $booking->fresh()->status);
        $this->assertNotSame('tersedia', $asset->fresh()->status_ketersediaan);
    }

    public function test_legacy_contacted_status_still_renders_with_an_archive_label(): void
    {
        $booking = $this->booking('contacted');

        $this->assertStringContainsString('arsip', $booking->status_label);
        $this->assertSame([], $booking->allowedAdminStatusTargets());
    }

    public function test_kepgub_form_requires_number_file_and_a_valid_signing_date(): void
    {
        $booking = $this->booking('governor_approval');
        $requirementId = BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id;

        $component = fn () => Livewire::actingAs($this->admin())->test(DocumentsRelationManager::class, [
            'ownerRecord' => $booking,
            'pageClass' => EditBooking::class,
        ]);

        $component()->callTableAction('create', data: ['booking_requirement_id' => $requirementId, 'status_verifikasi' => 'verified'])
            ->assertHasTableActionErrors(['nomor_dokumen' => 'required', 'tanggal_dokumen' => 'required', 'file_path' => 'required']);

        $component()->callTableAction('create', data: [
            'booking_requirement_id' => $requirementId,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => now()->addDay()->toDateString(),
            'status_verifikasi' => 'verified',
        ])->assertHasTableActionErrors(['tanggal_dokumen']);

        $component()->callTableAction('create', data: [
            'booking_requirement_id' => $requirementId,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => now()->subDays(60)->toDateString(),
            'status_verifikasi' => 'verified',
        ])->assertHasTableActionErrors(['tanggal_dokumen']);
    }

    public function test_kepgub_date_changes_are_recorded_in_the_history(): void
    {
        $booking = $this->booking('governor_approval');
        $this->actingAs($this->admin());
        $doc = $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'verified', '032/Kepgub/2026', '2026-11-20');

        $this->assertDatabaseHas('booking_status_histories', ['booking_id' => $booking->id, 'reason' => 'Keputusan Gubernur dicatat: No. 032/Kepgub/2026, tanggal 20/11/2026']);

        $doc->update(['tanggal_dokumen' => '2026-11-25']);

        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'reason' => 'Data Keputusan Gubernur diubah dari No. 032/Kepgub/2026, tanggal 20/11/2026 menjadi No. 032/Kepgub/2026, tanggal 25/11/2026',
            'source' => 'petugas',
        ]);
    }
}
