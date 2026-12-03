<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RouteParameterConstraintTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return array<string, array{string}>
     */
    public static function nonNumericIdUrls(): array
    {
        return [
            'dokumen (lihat)' => ['/booking-documents/BK-202612-0001/view'],
            'dokumen (unduh)' => ['/booking-documents/abc/download'],
            'bukti bayar' => ['/booking-payments/abc/view'],
            'kode bayar' => ['/booking-payments/abc/kode-bayar'],
            'proposal bisnis' => ['/status-booking/BK-202612-0001/proposal-bisnis'],
            'berita acara seleksi' => ['/status-booking/BK-202612-0001/berita-acara-seleksi'],
        ];
    }

    #[DataProvider('nonNumericIdUrls')]
    public function test_non_numeric_ids_return_not_found_instead_of_a_server_error(string $url): void
    {
        $this->actingAs(User::factory()->create(['role' => 'peminat']))
            ->get($url)
            ->assertNotFound();
    }
}
