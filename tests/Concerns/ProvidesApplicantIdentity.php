<?php

namespace Tests\Concerns;

trait ProvidesApplicantIdentity
{
    /**
     * Identitas wajib pemohon yang valid untuk form pengajuan.
     * Perorangan: NIK. Badan usaha: NIB, NPWP, dan NIK penanggung jawab.
     *
     * @return array<string, string>
     */
    protected function identityFields(string $type = 'perorangan'): array
    {
        if ($type === 'badan_usaha') {
            return [
                'nib' => '8120012345678',
                'npwp' => '0123456789012000',
                'nik_penanggung_jawab' => '3273010101900001',
            ];
        }

        return ['nik' => '3273010101900001'];
    }
}
