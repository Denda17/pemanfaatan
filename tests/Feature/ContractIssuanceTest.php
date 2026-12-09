<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetPemanfaatanResource\Pages\ListAssetPemanfaatans;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\DocumentsRelationManager;
use App\Filament\Widgets\RekapPemanfaatanTableWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Services\ContractIssuanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

class ContractIssuanceTest extends TestCase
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

    private function document(Booking $booking, string $kode, ?string $number = null, ?string $date = null): BookingDocument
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
            'status_verifikasi' => 'verified',
        ]);
    }

    /**
     * Booking skema sekaligus yang siap ditandatangani: Kepgub, PKS bernomor, dan bukti setor terverifikasi.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function signableBooking(array $overrides = [], ?string $pksNumber = '045/PKS/2026', ?string $pksDate = '2026-12-01'): Booking
    {
        $booking = Booking::create(array_merge([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'nama_instansi' => 'Perorangan',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(30),
        ], $overrides));

        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', '032/Kepgub/2026', now()->subDays(10)->toDateString());
        $this->document($booking, 'REQ_PERJANJIAN_SEWA', $pksNumber, $pksDate);
        $this->settleFirstPayment($booking);

        return $booking;
    }

    private function sign(Booking $booking): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Livewire::actingAs($admin)
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'contract_signed'])
            ->call('save');
    }

    public function test_signing_the_contract_issues_exactly_one_active_lease_with_the_right_data(): void
    {
        $booking = $this->signableBooking();

        $this->sign($booking);

        $this->assertSame('contract_signed', $booking->fresh()->status);
        $this->assertSame(1, AssetPemanfaatan::where('booking_id', $booking->id)->count());

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame($booking->asset_id, $lease->asset_id);
        $this->assertSame($this->applicant->id, $lease->user_id);
        $this->assertSame('Pemohon Uji', $lease->nama_mitra);
        $this->assertSame('Perorangan', $lease->jenis_mitra);
        $this->assertSame('081234567890', $lease->kontak_mitra);
        $this->assertSame('Sekaligus', $lease->mekanisme_pembayaran);
        $this->assertSame('045/PKS/2026', $lease->nomor_perjanjian);
        $this->assertSame('032/Kepgub/2026', $lease->nomor_kepgub);
        $this->assertSame('2026-12-01', $lease->tanggal_awal->toDateString());
        $this->assertSame('2029-11-30', $lease->tanggal_akhir->toDateString());
        $this->assertSame(3, $lease->jangka_waktu_tahun);
        $this->assertSame('aktif', $lease->status_perpanjangan);
        $this->assertSame('sewa_aktif', $lease->kategori_status);
        $this->assertEquals(60000000, $lease->besaran_sewa_tahunan);
        $this->assertEquals(180000000, $lease->total_sewa, 'default: nilai per tahun × durasi');
        $this->assertEquals($booking->asset->estimasi_tarif_tahunan, $lease->estimasi_tarif_tahunan_saat_pks);
        $this->assertSame('tersewa', $booking->asset->fresh()->status_ketersediaan);
    }

    public function test_saving_again_or_reissuing_never_creates_a_second_lease(): void
    {
        $booking = $this->signableBooking();
        $this->sign($booking);

        $booking->fresh()->update(['catatan_admin' => 'Disimpan ulang']);
        app(ContractIssuanceService::class)->issueFromBooking($booking->fresh());

        $this->assertSame(1, AssetPemanfaatan::where('booking_id', $booking->id)->count());
    }

    public function test_pks_without_number_and_date_blocks_signing_and_issues_no_lease(): void
    {
        $booking = $this->signableBooking(pksNumber: null, pksDate: null);

        $this->sign($booking);

        $this->assertSame('approved', $booking->fresh()->status);
        $this->assertStringContainsString('tanggal perjanjian', (string) $booking->fresh()->transitionBlockReason('contract_signed'));
        $this->assertSame(0, AssetPemanfaatan::where('booking_id', $booking->id)->count());
    }

    public function test_admin_records_the_pks_through_the_documents_panel_and_signing_then_issues_the_lease(): void
    {
        $booking = $this->signableBooking();
        $booking->documents()->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_PERJANJIAN_SEWA'))->delete();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $pksId = BookingRequirement::where('kode', 'REQ_PERJANJIAN_SEWA')->firstOrFail()->id;

        $panel = fn () => Livewire::actingAs($admin)->test(DocumentsRelationManager::class, [
            'ownerRecord' => $booking,
            'pageClass' => EditBooking::class,
        ]);

        $panel()->callTableAction('create', data: ['booking_requirement_id' => $pksId, 'status_verifikasi' => 'verified'])
            ->assertHasTableActionErrors(['nomor_dokumen' => 'required', 'tanggal_dokumen' => 'required', 'tanggal_perjanjian' => 'required']);

        $panel()->callTableAction('create', data: [
            'booking_requirement_id' => $pksId,
            'nomor_dokumen' => '045/PKS/2026',
            'tanggal_dokumen' => '2026-12-01',
            'tanggal_perjanjian' => '2026-12-01',
            'status_verifikasi' => 'verified',
        ])->assertHasNoTableActionErrors();

        $this->sign($booking);

        $this->assertSame('contract_signed', $booking->fresh()->status);
        $this->assertSame('045/PKS/2026', AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail()->nomor_perjanjian);
    }

    public function test_lease_starts_on_the_agreement_date_not_the_signing_date(): void
    {
        $booking = $this->signableBooking(pksDate: '2026-12-01');
        $booking->pksDocument()->update(['tanggal_perjanjian' => '2027-01-15']);

        $this->sign($booking);

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('2027-01-15', $lease->tanggal_awal->toDateString());
        $this->assertSame('2030-01-14', $lease->tanggal_akhir->toDateString());
    }

    public function test_pks_without_agreement_date_blocks_signing(): void
    {
        $booking = $this->signableBooking();
        $booking->pksDocument()->update(['tanggal_perjanjian' => null]);

        $this->sign($booking);

        $this->assertSame('approved', $booking->fresh()->status);
        $this->assertStringContainsString('tanggal perjanjian', (string) $booking->fresh()->transitionBlockReason('contract_signed'));
        $this->assertSame(0, AssetPemanfaatan::where('booking_id', $booking->id)->count());
    }

    public function test_agreement_date_field_is_only_for_the_pks_document(): void
    {
        $booking = $this->signableBooking();
        $booking->documents()->delete();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $pksId = BookingRequirement::where('kode', 'REQ_PERJANJIAN_SEWA')->firstOrFail()->id;
        $kepgubId = BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id;

        $panel = fn () => Livewire::actingAs($admin)->test(DocumentsRelationManager::class, [
            'ownerRecord' => $booking,
            'pageClass' => EditBooking::class,
        ]);

        $panel()->mountTableAction('create')
            ->setTableActionData(['booking_requirement_id' => $pksId])
            ->assertFormFieldExists('tanggal_perjanjian', 'mountedTableActionForm', fn ($field): bool => $field->getLabel() === 'Tanggal Perjanjian' && $field->isVisible())
            ->assertFormFieldExists('tanggal_dokumen', 'mountedTableActionForm', fn ($field): bool => $field->getLabel() === 'Tanggal Penandatanganan PKS');

        $panel()->callTableAction('create', data: [
            'booking_requirement_id' => $kepgubId,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => '2026-11-20',
            'tanggal_perjanjian' => '2027-01-01',
            'file_path' => UploadedFile::fake()->create('kepgub.pdf', 50, 'application/pdf'),
            'status_verifikasi' => 'verified',
        ])->assertHasNoTableActionErrors();

        $this->assertNull($booking->documents()->where('booking_requirement_id', $kepgubId)->firstOrFail()->tanggal_perjanjian);
    }

    public function test_pages_render_with_an_issued_lease_whose_tariff_is_still_empty(): void
    {
        $booking = $this->signableBooking();
        $this->sign($booking);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->get(route('catalog.show', $booking->asset->slug))->assertOk();
        Livewire::actingAs($admin)->test(ListAssetPemanfaatans::class)->assertSuccessful();
        Livewire::actingAs($admin)->test(RekapPemanfaatanTableWidget::class)->assertSuccessful();
        Livewire::actingAs($admin)->test(StatsOverviewWidget::class)->assertSuccessful();
    }

    public function test_business_applicant_uses_company_name_and_partial_lease_is_described(): void
    {
        $booking = $this->signableBooking([
            'tipe_pemohon' => 'badan_usaha',
            'nama_instansi' => 'PT Maju Bersama',
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'luas_diminta' => 400,
            'keterangan_lokasi_sebagian' => 'Sisi timur dekat jalan',
        ]);

        $this->sign($booking);

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('PT Maju Bersama', $lease->nama_mitra);
        $this->assertSame('Swasta / Mitra', $lease->jenis_mitra);
        $this->assertStringContainsString('Sewa sebagian: 400 m²', $lease->keterangan);
        $this->assertStringContainsString('Sisi timur dekat jalan', $lease->keterangan);
    }

    public function test_issued_lease_is_monitored_and_closed_by_the_expiry_command(): void
    {
        $booking = $this->signableBooking(['durasi_sewa_tahun' => 1], pksDate: '2024-01-15');
        $this->sign($booking);

        Artisan::call('bmd:check-expiring-leases');

        $this->assertSame('selesai', AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail()->status_perpanjangan);
    }

    public function test_excel_import_scope_does_not_overwrite_a_lease_issued_from_a_booking(): void
    {
        $booking = $this->signableBooking();
        $this->sign($booking);
        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->firstOrFail();

        AssetPemanfaatan::whereNull('booking_id')->updateOrCreate(
            ['asset_id' => $booking->asset_id],
            ['nama_mitra' => 'Mitra Dari Excel', 'jenis_pemanfaatan' => 'Sewa'],
        );

        $this->assertSame('Pemohon Uji', $lease->fresh()->nama_mitra);
        $this->assertSame(2, AssetPemanfaatan::where('asset_id', $booking->asset_id)->count());
    }
}
