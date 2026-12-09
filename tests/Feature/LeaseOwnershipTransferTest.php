<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetPemanfaatanResource\Pages\EditAssetPemanfaatan;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Memindahkan akun penyewa pada kontrak hasil aplikasi ikut memindahkan permohonannya.
 */
class LeaseOwnershipTransferTest extends TestCase
{
    use DatabaseTransactions;
    use SettlesFirstPayment;

    private User $admin;

    private User $oldOwner;

    private User $newOwner;

    private Booking $booking;

    private AssetPemanfaatan $lease;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->oldOwner = User::factory()->create(['role' => 'peminat', 'name' => 'Penanggung Jawab Lama']);
        $this->newOwner = User::factory()->create(['role' => 'peminat', 'name' => 'Penanggung Jawab Baru']);

        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'tersewa'])->id,
            'user_id' => $this->oldOwner->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->oldOwner->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'contract_signed',
            'tanggal_booking' => now()->subDays(30),
        ]);

        $this->settleFirstPayment($this->booking);

        BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_PERJANJIAN_SEWA')->firstOrFail()->id,
            'nomor_dokumen' => '045/PKS/2026',
            'tanggal_dokumen' => now()->toDateString(),
            'tanggal_perjanjian' => now()->toDateString(),
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);

        $this->lease = AssetPemanfaatan::create([
            'asset_id' => $this->booking->asset_id,
            'booking_id' => $this->booking->id,
            'user_id' => $this->oldOwner->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Pemohon Uji',
            'tanggal_awal' => now()->toDateString(),
            'tanggal_akhir' => now()->addYears(2)->toDateString(),
            'kategori_status' => 'sewa_aktif',
            'status_perpanjangan' => 'aktif',
        ]);
    }

    private function transferTo(?User $owner): void
    {
        Livewire::actingAs($this->admin)
            ->test(EditAssetPemanfaatan::class, ['record' => $this->lease->id])
            ->fillForm(['user_id' => $owner?->id])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_transfer_moves_the_booking_and_its_notification_email_and_leaves_an_audit_entry(): void
    {
        $this->transferTo($this->newOwner);

        $booking = $this->booking->fresh();
        $this->assertSame($this->newOwner->id, $booking->user_id);
        $this->assertSame($this->newOwner->email, $booking->email);

        $history = $booking->statusHistories()->first();
        $this->assertSame('contract_signed', $history->from_status);
        $this->assertSame('contract_signed', $history->to_status);
        $this->assertSame('petugas', $history->source);
        $this->assertSame($this->admin->id, $history->user_id);
        $this->assertStringContainsString('Penanggung Jawab Lama', $history->reason);
        $this->assertStringContainsString('Penanggung Jawab Baru', $history->reason);
    }

    public function test_new_owner_gains_and_old_owner_loses_access_to_the_status_page_and_documents(): void
    {
        $document = $this->booking->documents()->firstOrFail();

        $this->actingAs($this->oldOwner)->get(route('booking.status', $this->booking->kode_booking))->assertOk();
        $this->assertTrue($this->oldOwner->can('download', $document));

        $this->transferTo($this->newOwner);

        $this->actingAs($this->newOwner)->get(route('booking.status', $this->booking->kode_booking))->assertOk();
        $this->assertTrue($this->newOwner->fresh()->can('download', $document->fresh()));

        $this->actingAs($this->oldOwner)->get(route('booking.status', $this->booking->kode_booking))->assertForbidden();
        $this->assertFalse($this->oldOwner->fresh()->can('download', $document->fresh()));
    }

    public function test_clearing_the_account_does_not_null_the_booking_owner(): void
    {
        $this->transferTo(null);

        $this->assertNull($this->lease->fresh()->user_id);
        $this->assertSame($this->oldOwner->id, $this->booking->fresh()->user_id);
    }

    public function test_linking_an_imported_lease_without_a_booking_only_sets_the_account(): void
    {
        $legacy = AssetPemanfaatan::create([
            'asset_id' => Asset::factory()->create()->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Mitra Lama',
            'kategori_status' => 'sewa_aktif',
        ]);

        Livewire::actingAs($this->admin)
            ->test(EditAssetPemanfaatan::class, ['record' => $legacy->id])
            ->fillForm(['user_id' => $this->newOwner->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($this->newOwner->id, $legacy->fresh()->user_id);
    }

    public function test_only_active_applicant_accounts_can_be_chosen(): void
    {
        $inactive = User::factory()->create(['role' => 'peminat', 'is_active' => false]);
        $otherAdmin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $page = Livewire::actingAs($this->admin)->test(EditAssetPemanfaatan::class, ['record' => $this->lease->id]);

        $page->fillForm(['user_id' => $inactive->id])->call('save')->assertHasFormErrors(['user_id']);
        $page->fillForm(['user_id' => $otherAdmin->id])->call('save')->assertHasFormErrors(['user_id']);
    }

    public function test_notifications_are_not_sent_for_a_transfer(): void
    {
        Notification::fake();

        $this->transferTo($this->newOwner);

        Notification::assertNothingSent();
    }
}
