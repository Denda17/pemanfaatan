<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use App\Notifications\PaymentStatusChangedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\ProvidesSkpdData;
use Tests\TestCase;

/**
 * SKPD (Surat Ketetapan Penerimaan Daerah) wajib diunggah saat setoran disahkan lunas.
 */
class PaymentSkpdTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesSkpdData;

    private Booking $booking;

    private User $applicant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');

        $this->applicant = User::factory()->create(['role' => 'peminat']);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'bertahap',
            'status' => 'approved',
            'tanggal_booking' => now(),
        ]);
    }

    private function payment(string $status = 'pending_verifikasi', int $termin = 1): BookingPayment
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

    public function test_settling_requires_all_skpd_fields(): void
    {
        $payment = $this->payment();

        $this->manager()
            ->callTableAction('verifikasi_lunas', $payment, ['nominal_disetor' => 10000000])
            ->assertHasTableActionErrors(['id_registrasi_skpd', 'tanggal_penetapan_skpd', 'skpd_file_path']);

        $this->assertSame('pending_verifikasi', $payment->fresh()->status_pembayaran);
    }

    public function test_registration_id_must_be_digits_and_unique(): void
    {
        $other = $this->payment('lunas', 2);
        $other->settlementUnlocked = true;
        $other->update(['id_registrasi_skpd' => '2132730312266083']);
        $payment = $this->payment();

        $this->manager()
            ->callTableAction('verifikasi_lunas', $payment, $this->skpdData('ABC-123') + ['nominal_disetor' => 10000000])
            ->assertHasTableActionErrors(['id_registrasi_skpd']);

        $this->manager()
            ->callTableAction('verifikasi_lunas', $payment, $this->skpdData('2132730312266083') + ['nominal_disetor' => 10000000])
            ->assertHasTableActionErrors(['id_registrasi_skpd']);

        $this->assertSame('pending_verifikasi', $payment->fresh()->status_pembayaran);
    }

    public function test_settling_stores_skpd_and_logs_it(): void
    {
        $payment = $this->payment();

        $this->manager()
            ->callTableAction('verifikasi_lunas', $payment, $this->skpdData('2132730312266083') + ['nominal_disetor' => 10000000])
            ->assertHasNoTableActionErrors();

        $payment->refresh();
        $this->assertSame('lunas', $payment->status_pembayaran);
        $this->assertSame('2132730312266083', $payment->id_registrasi_skpd);
        $this->assertNotNull($payment->skpd_file_path);
        Storage::disk('local')->assertExists($payment->skpd_file_path);

        $log = AuditLog::where('auditable_id', $payment->id)->where('action', 'sahkan_lunas')->firstOrFail();
        $this->assertSame('2132730312266083', $log->new_values['id_registrasi_skpd']);
    }

    public function test_paid_email_mentions_skpd_registration_id(): void
    {
        $payment = $this->payment('lunas');
        $payment->settlementUnlocked = true;
        $payment->update(['id_registrasi_skpd' => '2132730312266083']);

        $mail = (new PaymentStatusChangedNotification($payment->fresh()))->toMail($this->applicant);

        $this->assertStringContainsString('2132730312266083', implode(' ', $mail->introLines));
    }

    public function test_skpd_can_be_corrected_with_reason_and_keeps_own_id_valid(): void
    {
        $payment = $this->payment();
        $this->manager()->callTableAction('verifikasi_lunas', $payment, $this->skpdData('2132730312266083') + ['nominal_disetor' => 10000000]);
        $payment->refresh();

        $this->manager()
            ->callTableAction('koreksi_pengesahan', $payment, ['jenis' => 'koreksi_skpd', 'id_registrasi_skpd' => '2132730312266084', 'tanggal_penetapan_skpd' => now()->toDateString(), 'alasan' => 'Salah ketik ID Registrasi SKPD'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('2132730312266084', $payment->fresh()->id_registrasi_skpd);
        $this->assertSame('lunas', $payment->fresh()->status_pembayaran);
        $log = AuditLog::where('auditable_id', $payment->id)->where('action', 'koreksi_skpd')->firstOrFail();
        $this->assertSame('2132730312266083', $log->old_values['id_registrasi_skpd']);
    }

    public function test_cancelling_settlement_releases_skpd_id_but_keeps_it_in_history(): void
    {
        $payment = $this->payment();
        $this->manager()->callTableAction('verifikasi_lunas', $payment, $this->skpdData('2132730312266083') + ['nominal_disetor' => 10000000]);
        $payment->refresh();

        $this->manager()->callTableAction('koreksi_pengesahan', $payment, ['jenis' => 'batalkan', 'alasan' => 'Dana belum masuk di mutasi RKUD']);

        $payment->refresh();
        $this->assertSame('pending_verifikasi', $payment->status_pembayaran);
        $this->assertNull($payment->id_registrasi_skpd);

        $log = AuditLog::where('auditable_id', $payment->id)->where('action', 'batalkan_pengesahan')->firstOrFail();
        $this->assertSame('2132730312266083', $log->old_values['id_registrasi_skpd']);

        $this->manager()
            ->callTableAction('verifikasi_lunas', $payment, $this->skpdData('2132730312266083') + ['nominal_disetor' => 10000000])
            ->assertHasNoTableActionErrors();
    }

    public function test_applicant_sees_skpd_and_only_owner_or_admin_can_open_it(): void
    {
        $payment = $this->payment();
        $this->manager()->callTableAction('verifikasi_lunas', $payment, $this->skpdData('2132730312266083') + ['nominal_disetor' => 10000000]);
        $payment->refresh();
        $payment->refresh();
        Storage::disk('local')->put($payment->skpd_file_path, "%PDF-1.4\nSKPD");

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $this->booking->kode_booking))
            ->assertOk()
            ->assertSee('2132730312266083');

        $this->actingAs($this->applicant)->get(route('booking.payments.skpd', $payment))->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'peminat']))->get(route('booking.payments.skpd', $payment))->assertForbidden();
    }
}
