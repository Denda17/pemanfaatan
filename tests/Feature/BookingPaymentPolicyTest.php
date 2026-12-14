<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class BookingPaymentPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private User $applicant;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->applicant = User::factory()->create(['role' => 'peminat']);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'bertahap',
            'status' => 'contract_signed',
            'tanggal_booking' => now(),
        ]);
    }

    private function payment(string $status = 'pending_verifikasi', int $termin = 2): BookingPayment
    {
        return BookingPayment::create([
            'booking_id' => $this->booking->id,
            'termin_ke' => $termin,
            'tahun_ke' => $termin,
            'nominal_kewajiban' => 10000000,
            'status_pembayaran' => $status,
            'file_path' => 'booking-termin-payments/x.pdf',
            'file_name' => 'x.pdf',
            'tanggal_jatuh_tempo' => now()->addDays(10),
        ]);
    }

    private function admin(bool $kepala = false, bool $active = true): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => $active, 'is_kepala_uptd' => $kepala]);
    }

    public function test_applicant_sees_only_own_payments_and_cannot_mutate(): void
    {
        $payment = $this->payment();
        $stranger = User::factory()->create(['role' => 'peminat']);

        $this->assertTrue(Gate::forUser($this->applicant)->allows('view', $payment));
        $this->assertFalse(Gate::forUser($stranger)->allows('view', $payment));

        foreach (['create', 'update', 'delete', 'verify', 'issueCode'] as $ability) {
            $argument = $ability === 'create' ? BookingPayment::class : $payment;
            $this->assertFalse(Gate::forUser($this->applicant)->allows($ability, $argument), "peminat tidak boleh {$ability}");
        }
    }

    public function test_kepala_uptd_can_only_view(): void
    {
        $payment = $this->payment();
        $kepala = $this->admin(kepala: true);

        $this->assertTrue(Gate::forUser($kepala)->allows('view', $payment));

        foreach (['create', 'update', 'delete', 'verify', 'issueCode'] as $ability) {
            $argument = $ability === 'create' ? BookingPayment::class : $payment;
            $this->assertFalse(Gate::forUser($kepala)->allows($ability, $argument), "kepala tidak boleh {$ability}");
        }
    }

    public function test_inactive_admin_has_no_access(): void
    {
        $payment = $this->payment('kode_diminta');
        $inactive = $this->admin(active: false);

        foreach (['view', 'update', 'delete', 'verify', 'issueCode'] as $ability) {
            $this->assertFalse(Gate::forUser($inactive)->allows($ability, $payment), "admin nonaktif tidak boleh {$ability}");
        }
    }

    public function test_petugas_can_manage_but_never_delete_settled_or_pending_verification(): void
    {
        $petugas = $this->admin();

        $this->assertTrue(Gate::forUser($petugas)->allows('create', BookingPayment::class));
        $this->assertTrue(Gate::forUser($petugas)->allows('verify', $this->payment('pending_verifikasi', 2)));
        $this->assertTrue(Gate::forUser($petugas)->allows('delete', $this->payment('kode_diminta', 3)));

        $this->assertFalse(Gate::forUser($petugas)->allows('delete', $this->payment('lunas', 4)));
        $this->assertFalse(Gate::forUser($petugas)->allows('delete', $this->payment('pending_verifikasi', 5)));
        $this->assertFalse(Gate::forUser($petugas)->allows('deleteAny', BookingPayment::class));
    }

    public function test_kepala_cannot_verify_through_the_admin_table(): void
    {
        $payment = $this->payment();

        Livewire::actingAs($this->admin(kepala: true))
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $this->booking, 'pageClass' => EditBooking::class])
            ->assertTableActionHidden('verifikasi_lunas', $payment)
            ->assertTableActionHidden('tolak_bukti', $payment)
            ->assertTableActionHidden('terbitkan_kode_bayar', $payment);

        $this->assertSame('pending_verifikasi', $payment->fresh()->status_pembayaran);
    }

    public function test_petugas_can_verify_through_the_admin_table(): void
    {
        $payment = $this->payment();

        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $this->booking, 'pageClass' => EditBooking::class])
            ->assertTableActionVisible('verifikasi_lunas', $payment)
            ->assertTableActionVisible('tolak_bukti', $payment);
    }

    public function test_delete_action_is_unavailable_for_settled_payment(): void
    {
        $lunas = $this->payment('lunas', 2);
        $open = $this->payment('kode_diminta', 3);

        Livewire::actingAs($this->admin())
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $this->booking, 'pageClass' => EditBooking::class])
            ->assertTableActionHidden('delete', $lunas)
            ->assertTableActionVisible('delete', $open);

        $this->assertDatabaseHas('booking_payments', ['id' => $lunas->id]);
    }
}
