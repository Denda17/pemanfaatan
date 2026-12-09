<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\StatusHistoriesRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class StatusHistoriesRelationManagerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_status_history_tab_renders_status_labels_for_each_change(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $booking = Booking::create([
            'asset_id' => Asset::factory()->create()->id,
            'user_id' => User::factory()->create()->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'pemohon@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        $booking->update(['status' => 'document_review']);
        $this->assertGreaterThan(0, $booking->statusHistories()->count());

        Livewire::actingAs($admin)
            ->test(StatusHistoriesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->assertSuccessful()
            ->assertCanSeeTableRecords($booking->statusHistories)
            ->assertSee('Perubahan Status');
    }
}
