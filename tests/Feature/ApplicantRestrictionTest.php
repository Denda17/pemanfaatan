<?php

namespace Tests\Feature;

use App\Exceptions\ApplicantRestrictedException;
use App\Filament\Resources\ApplicantRestrictionResource;
use App\Filament\Resources\ApplicantRestrictionResource\Pages\ListApplicantRestrictions;
use App\Filament\Resources\ApplicantRestrictionResource\Pages\ViewApplicantRestriction;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Models\ApplicantRestriction;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use App\Services\ApplicantRestrictionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class ApplicantRestrictionTest extends TestCase
{
    use DatabaseTransactions;

    private const NIK = '3273010101900001';

    private const NIK_B = '3273010101900002';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    private function admin(bool $kepala = false): User
    {
        if ($kepala) {
            User::where('is_kepala_uptd', true)->update(['is_kepala_uptd' => false]);
        }

        return User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => $kepala]);
    }

    /** @param array<string, mixed> $attributes */
    private function restriction(Asset $asset, array $attributes = []): ApplicantRestriction
    {
        return ApplicantRestriction::create($attributes + [
            'asset_id' => $asset->id,
            'tipe_pemohon' => 'perorangan',
            'nama_pemohon' => 'Pemohon Terbatas',
            'email' => 'terbatas@example.test',
            'kategori_alasan' => ApplicantRestriction::KATEGORI_ALASAN_LAIN,
            'catatan' => 'Catatan uji pembatasan',
            'cancelled_by' => $this->admin()->id,
            'cancelled_at' => now(),
            'status' => ApplicantRestriction::STATUS_AKTIF,
        ]);
    }

    /** @param array<string, mixed> $fields */
    private function submit(Asset $asset, array $fields): TestResponse
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        return $this->actingAs($user)->post(route('booking.store', $asset->slug), $fields + [
            'tipe_pemohon' => 'perorangan',
            'nama_pemohon' => 'Pemohon Uji',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
        ]);
    }

    private function asset(): Asset
    {
        return Asset::factory()->create(['status_ketersediaan' => 'tersedia']);
    }

    public function test_applicant_form_is_blocked_with_neutral_message_then_allowed_after_lift_or_on_other_asset(): void
    {
        $asset = $this->asset();
        $restriction = $this->restriction($asset, ['nik' => self::NIK]);

        $response = $this->submit($asset, ['nik' => '3273 0101.0190-0001']);
        $response->assertSessionHas('error', ApplicantRestriction::APPLICANT_BLOCK_MESSAGE);
        $this->assertStringNotContainsStringIgnoringCase('pembatasan', ApplicantRestriction::APPLICANT_BLOCK_MESSAGE);
        $this->assertStringNotContainsStringIgnoringCase('blacklist', ApplicantRestriction::APPLICANT_BLOCK_MESSAGE);
        $this->assertSame(0, Booking::where('asset_id', $asset->id)->count());

        $this->submit($this->asset(), ['nik' => self::NIK])->assertSessionHas('success');

        app(ApplicantRestrictionService::class)->lift($restriction, $this->admin(), 'ST/1', '2026-12-01', 'Sudah diizinkan');
        $this->submit($asset, ['nik' => self::NIK])->assertSessionHas('success');
    }

    public function test_cross_matching_between_nik_and_responsible_person_nik_nib_and_npwp(): void
    {
        $asset = $this->asset();
        $this->restriction($asset, [
            'tipe_pemohon' => 'badan_usaha',
            'nib' => '8120012345678',
            'npwp' => '012345678901200',
            'nik_penanggung_jawab' => self::NIK,
        ]);
        $this->restriction($asset, ['nik' => self::NIK_B]);

        // NIK perorangan cocok NIK penanggung jawab entri badan usaha
        $this->assertNotNull(ApplicantRestriction::blocking($asset->id, ['nik' => self::NIK]));
        // NIK penanggung jawab pemohon badan usaha cocok NIK perorangan entri
        $this->assertNotNull(ApplicantRestriction::blocking($asset->id, ['nik_penanggung_jawab' => self::NIK_B]));
        $this->assertNotNull(ApplicantRestriction::blocking($asset->id, ['nib' => '8120.0123.45678']));
        $this->assertNotNull(ApplicantRestriction::blocking($asset->id, ['npwp' => '01.234.567.8-901.200']));
        $this->assertNull(ApplicantRestriction::blocking($asset->id, ['nik' => '3273010101900099', 'nib' => '8120012345679']));

        $this->submit($asset, [
            'tipe_pemohon' => 'badan_usaha',
            'nama_instansi' => 'CV Baru',
            'nib' => '8120099999999',
            'npwp' => '098765432109800',
            'nik_penanggung_jawab' => self::NIK_B,
        ])->assertSessionHas('error', ApplicantRestriction::APPLICANT_BLOCK_MESSAGE);
    }

    public function test_empty_identity_never_matches(): void
    {
        $asset = $this->asset();
        $this->restriction($asset, ['nama_pemohon' => 'Tanpa Identitas']);

        $this->assertNull(ApplicantRestriction::blocking($asset->id, []));
        $this->assertNull(ApplicantRestriction::blocking($asset->id, ['nik' => '', 'nib' => null, 'npwp' => ' - ']));
        $this->submit($asset, ['nik' => self::NIK])->assertSessionHas('success');
    }

    public function test_admin_create_booking_shows_message_and_creates_nothing(): void
    {
        $asset = $this->asset();
        $this->restriction($asset, ['nik' => self::NIK]);

        Livewire::actingAs($this->admin())
            ->test(CreateBooking::class)
            ->fillForm([
                'asset_id' => $asset->id,
                'tipe_pemohon' => 'perorangan',
                'nama_pemohon' => 'Input Manual',
                'nik' => self::NIK,
                'nomor_whatsapp' => '081234567890',
                'durasi_sewa_tahun' => 2,
                'skema_pembayaran' => 'sekaligus',
                'nilai_sewa_tahunan' => 60000000,
                'status' => 'pending',
            ])
            ->call('create')
            ->assertNotified('Pemohon Tercatat pada Daftar Pembatasan');

        $this->assertSame(0, Booking::where('asset_id', $asset->id)->count());
    }

    public function test_model_guard_blocks_direct_creation(): void
    {
        $asset = $this->asset();
        $this->restriction($asset, ['nik' => self::NIK]);

        $this->expectException(ApplicantRestrictedException::class);

        Booking::create([
            'asset_id' => $asset->id,
            'nama_pemohon' => 'Langsung',
            'tipe_pemohon' => 'perorangan',
            'nik' => self::NIK,
            'nomor_whatsapp' => '081234567890',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);
    }

    public function test_lift_succeeds_with_letter_and_keeps_the_entry(): void
    {
        $this->assertTrue(ApplicantRestriction::LIFT_LETTER_REQUIRED);
        $admin = $this->admin();
        $restriction = $this->restriction($this->asset(), ['nik' => self::NIK]);

        app(ApplicantRestrictionService::class)->lift($restriction, $admin, 'ST/12/2026', '2026-12-01', 'Sudah diselesaikan');

        $restriction->refresh();
        $this->assertSame(ApplicantRestriction::STATUS_DICABUT, $restriction->status);
        $this->assertSame($admin->id, $restriction->lifted_by);
        $this->assertSame('ST/12/2026', $restriction->nomor_surat_pencabutan);
        $this->assertSame('Sudah diselesaikan', $restriction->alasan_pencabutan);
        $this->assertNotNull($restriction->lifted_at);
        $this->assertDatabaseHas('applicant_restrictions', ['id' => $restriction->id]);
    }

    public function test_lift_requires_reason_and_by_default_the_letter(): void
    {
        $admin = $this->admin();
        $restriction = $this->restriction($this->asset());
        $service = app(ApplicantRestrictionService::class);

        foreach ([['ST/1', '2026-12-01', ''], [null, '2026-12-01', 'Alasan'], ['ST/1', null, 'Alasan']] as [$nomor, $tanggal, $alasan]) {
            try {
                $service->lift($restriction, $admin, $nomor, $tanggal, $alasan);
                $this->fail('Seharusnya ditolak.');
            } catch (\DomainException) {
                $this->assertSame(ApplicantRestriction::STATUS_AKTIF, $restriction->fresh()->status);
            }
        }
    }

    public function test_head_and_non_admin_cannot_lift_and_double_lift_is_rejected(): void
    {
        $restriction = $this->restriction($this->asset());
        $service = app(ApplicantRestrictionService::class);

        foreach ([$this->admin(true), User::factory()->create(['role' => 'peminat'])] as $actor) {
            $this->assertFalse($service->canLift($restriction, $actor));
            try {
                $service->lift($restriction, $actor, 'ST/1', '2026-12-01', 'Alasan');
                $this->fail('Seharusnya ditolak.');
            } catch (\DomainException) {
                $this->assertSame(ApplicantRestriction::STATUS_AKTIF, $restriction->fresh()->status);
            }
        }

        $admin = $this->admin();
        $service->lift($restriction, $admin, 'ST/1', '2026-12-01', 'Alasan');
        $this->assertFalse($service->canLift($restriction->fresh(), $admin));
        $this->expectException(\DomainException::class);
        $service->lift($restriction->fresh(), $admin, 'ST/2', '2026-12-02', 'Lagi');
    }

    public function test_resource_access_and_lift_action_visibility(): void
    {
        $restriction = $this->restriction($this->asset(), ['nik' => self::NIK]);

        $this->actingAs($this->admin(true))->get(ApplicantRestrictionResource::getUrl('index'))->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'peminat']))->get(ApplicantRestrictionResource::getUrl('index'))->assertForbidden();

        Livewire::actingAs($this->admin(true))->test(ListApplicantRestrictions::class)
            ->assertCanSeeTableRecords([$restriction])
            ->assertTableActionHidden('cabut', $restriction);
        Livewire::actingAs($this->admin(true))->test(ViewApplicantRestriction::class, ['record' => $restriction->id])
            ->assertActionHidden('cabut');

        $admin = $this->admin();
        Livewire::actingAs($admin)->test(ListApplicantRestrictions::class)
            ->assertTableActionVisible('cabut', $restriction)
            ->callTableAction('cabut', $restriction, [
                'nomor_surat_pencabutan' => 'ST/9/2026',
                'tanggal_surat_pencabutan' => '2026-12-01',
                'alasan_pencabutan' => 'Sudah diizinkan UPTD',
            ])
            ->assertNotified('Pembatasan Dicabut');

        $this->assertSame(ApplicantRestriction::STATUS_DICABUT, $restriction->fresh()->status);
        Livewire::actingAs($admin)->test(ViewApplicantRestriction::class, ['record' => $restriction->id])
            ->assertActionHidden('cabut');
    }
}
