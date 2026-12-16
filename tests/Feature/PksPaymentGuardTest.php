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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Dokumen PKS tidak boleh dibuat, diubah, atau diverifikasi sebelum setoran pertama disahkan lunas,
 * baik lewat model maupun lewat relation manager dokumen di panel admin.
 */
class PksPaymentGuardTest extends TestCase
{
    use DatabaseTransactions;
    use SettlesFirstPayment;

    private User $admin;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(30),
        ]);
    }

    private function pksId(): int
    {
        return BookingRequirement::where('kode', 'REQ_PERJANJIAN_SEWA')->firstOrFail()->id;
    }

    private function manager(): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(DocumentsRelationManager::class, ['ownerRecord' => $this->booking, 'pageClass' => EditBooking::class])
            ->set('activeTab', 'administrasi');
    }

    private function pksData(): array
    {
        return [
            'booking_requirement_id' => $this->pksId(),
            'nomor_dokumen' => '045/PKS/2026',
            'tanggal_dokumen' => now()->toDateString(),
            'tanggal_perjanjian' => now()->toDateString(),
            'file_path' => UploadedFile::fake()->create('pks.pdf', 50, 'application/pdf'),
            'status_verifikasi' => 'verified',
        ];
    }

    public function test_the_model_rejects_a_pks_before_the_first_payment_is_settled(): void
    {
        $this->expectException(ValidationException::class);

        BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => $this->pksId(),
            'file_path' => 'booking-documents/x.pdf',
            'status_verifikasi' => 'pending',
        ]);
    }

    public function test_other_documents_are_unaffected_by_the_guard(): void
    {
        $kepgub = BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => now()->toDateString(),
            'file_path' => 'booking-documents/kepgub.pdf',
            'status_verifikasi' => 'verified',
        ]);

        $this->assertTrue($kepgub->exists);
    }

    public function test_a_pks_cannot_be_created_through_the_filament_documents_manager_before_payment(): void
    {
        $this->manager()
            ->callTableAction('create', data: $this->pksData());

        $this->assertSame(0, $this->booking->documents()->count());
    }

    public function test_a_pks_cannot_be_edited_or_verified_through_filament_before_payment(): void
    {
        // PKS tercatat saat lunas, lalu setoran dikembalikan ke status menunggu verifikasi.
        $payment = $this->settleFirstPayment($this->booking);
        $pks = BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => $this->pksId(),
            'nomor_dokumen' => '045/PKS/2026',
            'tanggal_dokumen' => now()->toDateString(),
            'file_path' => 'booking-documents/pks.pdf',
            'status_verifikasi' => 'pending',
        ]);
        $payment->settlementUnlocked = true;
        $payment->update(['status_pembayaran' => 'pending_verifikasi']);
        $payment->settlementUnlocked = false;

        $this->manager()->callTableAction('verifikasi', $pks);
        $this->assertSame('pending', $pks->fresh()->status_verifikasi);

        $this->manager()->callTableAction('edit', $pks, data: ['nomor_dokumen' => '999/PKS/2026'] + $this->pksData());
        $this->assertSame('045/PKS/2026', $pks->fresh()->nomor_dokumen);

        $payment->update(['status_pembayaran' => 'lunas']);
        $this->manager()->callTableAction('verifikasi', $pks);
        $this->assertSame('verified', $pks->fresh()->status_verifikasi);
    }

    public function test_a_pks_can_be_created_through_filament_once_the_payment_is_settled(): void
    {
        $this->settleFirstPayment($this->booking);

        $this->manager()
            ->callTableAction('create', data: $this->pksData())
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $this->booking->documents()->count());
    }
}
