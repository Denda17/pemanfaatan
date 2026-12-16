<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;

trait ProvidesSkpdData
{
    /**
     * Isian SKPD yang wajib pada tindakan Sahkan Lunas.
     *
     * @return array<string, mixed>
     */
    protected function skpdData(?string $idRegistrasi = null): array
    {
        return [
            'id_registrasi_skpd' => $idRegistrasi ?? (string) random_int(1000000000000000, 9999999999999999),
            'tanggal_penetapan_skpd' => now()->toDateString(),
            'skpd_file_path' => UploadedFile::fake()->create('skpd.pdf', 50, 'application/pdf'),
        ];
    }
}
