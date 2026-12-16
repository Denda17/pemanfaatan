<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\ApplicantRestriction;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\User;
use App\Services\ApplicantRestrictionService;
use App\Services\BookingCancellationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class AuditAndTransitionGuardTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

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

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);
    }

    /** @param array<string, mixed> $attributes */
    private function booking(string $status = 'document_review', array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'pemohon.'.uniqid().'@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ] + $this->identityFields());
    }

    public function test_rent_value_changes_are_audited_with_actor_and_old_values(): void
    {
        $admin = $this->admin();
        $booking = $this->booking('negotiation', ['nilai_sewa_tahunan' => 10000000, 'total_nilai_sewa' => 20000000]);
        $this->assertSame(0, AuditLog::where('booking_id', $booking->id)->where('action', 'nilai_sewa_diubah')->count());

        $this->actingAs($admin);
        $booking->update(['nilai_sewa_tahunan' => 12000000, 'total_nilai_sewa' => 24000000]);

        $log = AuditLog::where('booking_id', $booking->id)->where('action', 'nilai_sewa_diubah')->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertEquals(10000000, $log->old_values['nilai_sewa_tahunan']);
        $this->assertEquals(12000000, $log->new_values['nilai_sewa_tahunan']);
    }

    public function test_unrelated_booking_updates_are_not_audited_as_value_changes(): void
    {
        $booking = $this->booking('negotiation', ['nilai_sewa_tahunan' => 10000000]);

        $booking->update(['catatan_admin' => 'Catatan biasa']);

        $this->assertSame(0, AuditLog::where('booking_id', $booking->id)->where('action', 'nilai_sewa_diubah')->count());
    }

    public function test_cancellation_and_lifting_are_audited(): void
    {
        $admin = $this->admin();
        $booking = $this->booking('document_review');

        $restriction = app(BookingCancellationService::class)->cancel($booking, $admin, ApplicantRestriction::KATEGORI_ALASAN_LAIN, 'Pemohon tidak kooperatif saat verifikasi');

        $cancel = AuditLog::where('booking_id', $booking->id)->where('action', 'pengajuan_dibatalkan_petugas')->sole();
        $this->assertSame($admin->id, $cancel->user_id);
        $this->assertSame($restriction->id, $cancel->auditable_id);
        $this->assertSame('Pemohon tidak kooperatif saat verifikasi', $cancel->reason);
        $this->assertSame('document_review', $cancel->new_values['status_sebelumnya']);

        app(ApplicantRestrictionService::class)->lift($restriction, $admin, 'ST/9/2026', '2026-12-01', 'Sudah diselesaikan');

        $lift = AuditLog::where('booking_id', $booking->id)->where('action', 'pembatasan_dicabut')->sole();
        $this->assertSame($admin->id, $lift->user_id);
        $this->assertSame('Sudah diselesaikan', $lift->reason);
        $this->assertSame('ST/9/2026', $lift->new_values['nomor_surat_pencabutan']);
        $this->assertSame('2026-12-01', $lift->new_values['tanggal_surat_pencabutan']);
    }

    public function test_model_blocks_skipping_negotiation_from_survey(): void
    {
        foreach (['governor_approval', 'approved', 'contract_signed'] as $target) {
            $booking = $this->booking('field_survey');

            try {
                $booking->update(['status' => $target]);
                $this->fail("Lompatan Survei ke {$target} seharusnya ditolak.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Negosiasi', $e->errors()['status'][0]);
            }

            $this->assertSame('field_survey', $booking->fresh()->status);
        }

        $booking = $this->booking('field_survey');
        $booking->update(['status' => 'negotiation']);
        $this->assertSame('negotiation', $booking->fresh()->status);
    }

    public function test_survey_option_is_hidden_while_the_submission_window_is_open(): void
    {
        $booking = $this->booking('document_review');
        $booking->asset->forceFill(['booking_deadline_at' => now()->addDays(3)])->saveQuietly();

        $options = BookingResource::statusOptionsFor($booking->fresh());
        $this->assertArrayNotHasKey('field_survey', $options);
        $this->assertArrayHasKey('document_review', $options);
        $this->assertArrayHasKey('rejected', $options);

        $booking->asset->forceFill(['booking_deadline_at' => now()->subMinute()])->saveQuietly();
        $this->assertArrayHasKey('field_survey', BookingResource::statusOptionsFor($booking->fresh()));
    }

    public function test_cancelled_status_has_a_label_in_admin_options(): void
    {
        $this->assertSame('Dibatalkan Petugas', BookingResource::allStatusOptions()['cancelled']);
    }

    public function test_booking_audit_modal_lists_changes_with_money_formatting(): void
    {
        $admin = $this->admin();
        $booking = $this->booking('negotiation', ['nilai_sewa_tahunan' => 10000000, 'total_nilai_sewa' => 20000000]);
        $this->actingAs($admin);
        $booking->update(['nilai_sewa_tahunan' => 12000000]);

        Livewire::test(EditBooking::class, ['record' => $booking->getRouteKey()])
            ->mountAction('riwayat_audit')
            ->assertSee('Nilai sewa diubah')
            ->assertSee('Rp 12.000.000')
            ->assertSee($admin->name);
    }
}
