<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Dari tab daftar yang berfokus pembayaran, klik baris langsung membuka tab Pelunasan Uang Sewa.
 */
class BookingListPaymentShortcutTest extends TestCase
{
    use DatabaseTransactions;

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
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'approved',
            'tanggal_booking' => now(),
        ]);
        BookingPayment::create([
            'booking_id' => $this->booking->id,
            'termin_ke' => 1,
            'nominal_kewajiban' => 1000000,
            'status_pembayaran' => 'kode_diminta',
        ]);
    }

    private function recordUrl(string $tab): ?string
    {
        $component = Livewire::actingAs($this->admin)->test(ListBookings::class)->set('activeTab', $tab);

        return $component->instance()->getTable()->getRecordUrl($this->booking);
    }

    public function test_payment_tabs_open_the_payments_relation_manager(): void
    {
        $index = array_search(TerminPaymentsRelationManager::class, BookingResource::getRelations(), true);

        foreach (['minta_kode_bayar', 'verifikasi_bayar'] as $tab) {
            $url = $this->recordUrl($tab);

            $this->assertStringContainsString('/edit', $url);
            $this->assertStringContainsString('activeRelationManager='.$index, $url, $tab);
        }
    }

    public function test_other_tabs_keep_the_default_behaviour(): void
    {
        foreach (['semua', 'baru'] as $tab) {
            $this->assertStringNotContainsString('activeRelationManager', (string) $this->recordUrl($tab), $tab);
        }
    }

    public function test_edit_page_with_the_parameter_shows_the_payments_tab(): void
    {
        $index = array_search(TerminPaymentsRelationManager::class, BookingResource::getRelations(), true);

        Livewire::actingAs($this->admin)
            ->withQueryParams(['activeRelationManager' => $index])
            ->test(EditBooking::class, ['record' => $this->booking->id])
            ->assertSet('activeRelationManager', (string) $index)
            ->assertSee('Pelunasan Uang Sewa');
    }
}
