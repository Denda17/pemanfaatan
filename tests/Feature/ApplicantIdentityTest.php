<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class ApplicantIdentityTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function form(string $type, array $fields): array
    {
        return array_merge([
            'tipe_pemohon' => $type,
            'nama_pemohon' => 'Pemohon Uji',
            'nama_instansi' => $type === 'badan_usaha' ? 'CV Uji Jabar' : null,
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
        ], $fields);
    }

    private function submit(array $data): TestResponse
    {
        $asset = Asset::factory()->create(['status_ketersediaan' => 'tersedia']);
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        return $this->actingAs($user)->post(route('booking.store', $asset->slug), $data);
    }

    public function test_individual_without_nik_and_business_without_its_numbers_are_rejected(): void
    {
        $this->submit($this->form('perorangan', []))->assertSessionHasErrors(['nik']);
        $this->submit($this->form('badan_usaha', []))->assertSessionHasErrors(['nib', 'npwp', 'nik_penanggung_jawab'])->assertSessionDoesntHaveErrors(['nik']);
    }

    public function test_wrong_lengths_are_rejected_per_field(): void
    {
        $this->submit($this->form('perorangan', ['nik' => '320101010190001']))->assertSessionHasErrors(['nik']);
        $this->submit($this->form('badan_usaha', ['nib' => '812001234567', 'npwp' => '01234567890120', 'nik_penanggung_jawab' => '327301010190000']))
            ->assertSessionHasErrors(['nib', 'npwp', 'nik_penanggung_jawab']);
        $this->submit($this->form('badan_usaha', ['nib' => '8120012345678', 'npwp' => '01234567890120000', 'nik_penanggung_jawab' => '3273010101900001']))
            ->assertSessionHasErrors(['npwp'])->assertSessionDoesntHaveErrors(['nib', 'nik_penanggung_jawab']);
        $this->submit($this->form('badan_usaha', ['nib' => '8120012345678', 'npwp' => '012345678901200', 'nik_penanggung_jawab' => '3273010101900001']))
            ->assertSessionDoesntHaveErrors(['npwp']);
    }

    public function test_formatted_input_is_normalized_and_primary_identity_fills_nik_atau_nib(): void
    {
        $this->submit($this->form('perorangan', ['nik' => '3273 0101-0190.0001']))->assertSessionHasNoErrors()->assertSessionHas('success');

        $individual = Booking::where('nik', '3273010101900001')->firstOrFail();
        $this->assertSame('3273010101900001', $individual->nik);
        $this->assertSame('3273010101900001', $individual->nik_atau_nib);

        $this->submit($this->form('badan_usaha', ['nib' => '8120.0123.45678', 'npwp' => '01.234.567.8-901.200', 'nik_penanggung_jawab' => '3273 0101 0190 0002']))
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $business = Booking::where('nib', '8120012345678')->firstOrFail();
        $this->assertSame('012345678901200', $business->npwp);
        $this->assertSame('3273010101900002', $business->nik_penanggung_jawab);
        $this->assertNull($business->nik);
        $this->assertSame('8120012345678', $business->nik_atau_nib);
        $this->assertSame('8120 •••• •••• 5678', $business->masked_nib);
    }

    public function test_admin_create_form_requires_identity_by_applicant_type(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Livewire::actingAs($admin)->test(CreateBooking::class)
            ->fillForm(['tipe_pemohon' => 'perorangan', 'status' => 'pending'])
            ->call('create')
            ->assertHasFormErrors(['nik' => 'required']);

        Livewire::actingAs($admin)->test(CreateBooking::class)
            ->fillForm(['tipe_pemohon' => 'badan_usaha', 'status' => 'pending'])
            ->call('create')
            ->assertHasFormErrors(['nib' => 'required', 'npwp' => 'required', 'nik_penanggung_jawab' => 'required']);

        Livewire::actingAs($admin)->test(CreateBooking::class)
            ->fillForm(['tipe_pemohon' => 'perorangan', 'status' => 'pending', 'nik' => '12345'])
            ->call('create')
            ->assertHasFormErrors(['nik']);
    }

    public function test_closed_legacy_booking_without_identity_can_still_be_edited_but_active_one_cannot(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $asset = Asset::factory()->create();

        $closed = Booking::create([
            'asset_id' => $asset->id,
            'nama_pemohon' => 'Lama Tertutup',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'cancelled',
            'tanggal_booking' => now()->subDays(30),
        ]);

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $closed->id])
            ->fillForm(['catatan_admin' => 'Arsip lama'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Arsip lama', $closed->fresh()->catatan_admin);

        $active = Booking::create([
            'asset_id' => Asset::factory()->create()->id,
            'nama_pemohon' => 'Lama Aktif',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $active->id])
            ->fillForm(['catatan_admin' => 'Cek'])
            ->call('save')
            ->assertHasFormErrors(['nik' => 'required']);

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $active->id])
            ->fillForm(['nik' => '3273.0101.0190.0003'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('3273010101900003', $active->fresh()->nik);
    }
}
