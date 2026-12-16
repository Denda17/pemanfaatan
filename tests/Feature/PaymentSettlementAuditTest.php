<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\ProvidesSkpdData;
use Tests\TestCase;

/**
 * Setoran lunas dikunci; perubahan hanya lewat tindakan resmi dan tercatat di jejak audit.
 */
class PaymentSettlementAuditTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesSkpdData;

    private Booking $booking;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $applicant = User::factory()->create(['role' => 'peminat']);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'bertahap',
            'status' => 'approved',
            'tanggal_booking' => now(),
        ]);
    }

    private function payment(string $status, int $termin = 1): BookingPayment
    {
        return BookingPayment::create([
            'booking_id' => $this->booking->id,
            'termin_ke' => $termin,
            'tahun_ke' => 'Tahun ke-'.$termin,
            'nominal_kewajiban' => 10000000,
            'nominal_disetor' => $status === 'lunas' ? 10000000 : null,
            'status_pembayaran' => $status,
            'file_path' => 'booking-termin-payments/x.pdf',
            'file_name' => 'x.pdf',
        ]);
    }

    private function manager()
    {
        return Livewire::actingAs($this->admin)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $this->booking, 'pageClass' => EditBooking::class]);
    }

    public function test_settle_action_is_audited_with_actor_and_values(): void
    {
        $payment = $this->payment('pending_verifikasi');

        $this->manager()->callTableAction('verifikasi_lunas', $payment, $this->skpdData() + ['nominal_disetor' => 10000000]);

        $log = AuditLog::where('auditable_id', $payment->id)->where('action', 'sahkan_lunas')->firstOrFail();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame('pending_verifikasi', $log->old_values['status_pembayaran']);
        $this->assertSame('lunas', $log->new_values['status_pembayaran']);
        $this->assertSame($this->booking->id, $log->booking_id);
    }

    public function test_model_refuses_direct_change_of_settled_payment(): void
    {
        $payment = $this->payment('lunas');

        $this->expectException(\LogicException::class);
        $payment->update(['nominal_disetor' => 1]);
    }

    public function test_edit_form_cannot_set_lunas_nor_change_settled_amount(): void
    {
        $pending = $this->payment('pending_verifikasi', 2);

        $this->manager()
            ->callTableAction('edit', $pending, ['status_pembayaran' => 'lunas'])
            ->assertHasTableActionErrors(['status_pembayaran']);
        $this->assertSame('pending_verifikasi', $pending->fresh()->status_pembayaran);

        $settled = $this->payment('lunas', 1);
        $this->manager()->callTableAction('edit', $settled, ['nominal_disetor' => 5, 'status_pembayaran' => 'ditolak', 'catatan' => 'ubah catatan']);
        $settled->refresh();
        $this->assertSame('lunas', $settled->status_pembayaran);
        $this->assertEquals(10000000, $settled->nominal_disetor);
    }

    public function test_correction_requires_reason_and_logs_old_and_new_amount(): void
    {
        $payment = $this->payment('lunas');

        $this->manager()
            ->callTableAction('koreksi_pengesahan', $payment, ['jenis' => 'koreksi_nominal', 'nominal_disetor' => 9000000, 'alasan' => 'pendek'])
            ->assertHasTableActionErrors(['alasan']);

        $this->manager()
            ->callTableAction('koreksi_pengesahan', $payment, ['jenis' => 'koreksi_nominal', 'nominal_disetor' => 9000000, 'alasan' => 'Salah ketik nominal saat pengesahan'])
            ->assertHasNoTableActionErrors();

        $this->assertEquals(9000000, $payment->fresh()->nominal_disetor);
        $this->assertEquals(9000000, $this->booking->fresh()->nominal_disetor_pertama);

        $log = AuditLog::where('auditable_id', $payment->id)->where('action', 'koreksi_nominal')->firstOrFail();
        $this->assertSame('Salah ketik nominal saat pengesahan', $log->reason);
        $this->assertEquals(10000000, $log->old_values['nominal_disetor']);
        $this->assertEquals(9000000, $log->new_values['nominal_disetor']);
    }

    public function test_cancel_settlement_returns_to_pending_and_is_audited(): void
    {
        $payment = $this->payment('lunas');
        $this->booking->update(['nominal_disetor_pertama' => 10000000]);

        $this->manager()
            ->callTableAction('koreksi_pengesahan', $payment, ['jenis' => 'batalkan', 'alasan' => 'Dana belum masuk di mutasi RKUD'])
            ->assertHasNoTableActionErrors();

        $payment->refresh();
        $this->assertSame('pending_verifikasi', $payment->status_pembayaran);
        $this->assertNull($payment->verified_by);
        $this->assertNull($this->booking->fresh()->nominal_disetor_pertama);
        $this->assertTrue(AuditLog::where('auditable_id', $payment->id)->where('action', 'batalkan_pengesahan')->exists());
    }

    public function test_cannot_cancel_first_settlement_after_contract_signed(): void
    {
        $payment = $this->payment('lunas');
        $this->booking->update(['status' => 'contract_signed']);

        $this->manager()->callTableAction('koreksi_pengesahan', $payment, ['jenis' => 'batalkan', 'alasan' => 'Percobaan pembatalan setelah PKS']);

        $this->assertSame('lunas', $payment->fresh()->status_pembayaran);
    }

    public function test_correction_action_is_hidden_for_kepala_and_for_unsettled_payments(): void
    {
        $settled = $this->payment('lunas', 1);
        $pending = $this->payment('pending_verifikasi', 2);
        $kepala = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => true]);

        Livewire::actingAs($kepala)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $this->booking, 'pageClass' => EditBooking::class])
            ->assertTableActionHidden('koreksi_pengesahan', $settled);

        $this->manager()->assertTableActionHidden('koreksi_pengesahan', $pending);
        $this->manager()->assertTableActionVisible('koreksi_pengesahan', $settled);
    }

    public function test_history_modal_lists_changes(): void
    {
        $payment = $this->payment('pending_verifikasi');
        $this->manager()->callTableAction('verifikasi_lunas', $payment, $this->skpdData() + ['nominal_disetor' => 10000000]);

        $this->manager()->mountTableAction('riwayat_perubahan', $payment)->assertSee('Disahkan lunas');
    }
}
