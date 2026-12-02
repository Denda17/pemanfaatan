<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\AssetUnit;
use Illuminate\Database\Seeder;

/**
 * Data dummy aset siap sewa untuk menguji alur peminat dari registrasi sampai selesai.
 * Jalankan: php artisan db:seed --class=DummyAssetSeeder
 *
 * Aman dijalankan ulang: aset dikenali lewat kode_aset (DUMMY-xxx), dan status ketersediaan
 * aset/unit yang sudah ada tidak dikembalikan ke "tersedia".
 */
class DummyAssetSeeder extends Seeder
{
    private const PHOTOS = [
        'gedung' => [
            'https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1497366216548-37526070297c?auto=format&fit=crop&w=1200&q=80',
        ],
        'ruko' => [
            'https://images.unsplash.com/photo-1577495508048-b635879837f1?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1555396273-367ea4eb4db5?auto=format&fit=crop&w=1200&q=80',
        ],
        'lahan' => [
            'https://images.unsplash.com/photo-1500382017468-9049fed747ef?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1472214103451-9374bd1c798e?auto=format&fit=crop&w=1200&q=80',
        ],
        'rumah' => [
            'https://images.unsplash.com/photo-1512917774080-9991f1c4c750?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1513694203232-719a280e022f?auto=format&fit=crop&w=1200&q=80',
        ],
        'kios' => [
            'https://images.unsplash.com/photo-1524758631624-e2822e304c36?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1517245386807-bb43f82c33c4?auto=format&fit=crop&w=1200&q=80',
        ],
    ];

    public function run(): void
    {
        foreach ($this->assets() as $definition) {
            $units = $definition['units'] ?? [];
            unset($definition['units']);

            $asset = Asset::firstOrNew(['kode_aset' => $definition['kode_aset']]);

            if ($asset->exists) {
                unset($definition['status_ketersediaan']);
            }

            $asset->fill($definition)->save();

            foreach ($units as $unit) {
                $record = AssetUnit::firstOrNew(['asset_id' => $asset->id, 'nomor_unit' => $unit['nomor_unit']]);

                if ($record->exists) {
                    unset($unit['status_ketersediaan']);
                }

                $record->fill($unit + ['asset_id' => $asset->id])->save();
            }
        }

        $this->command?->info('5 aset dummy siap sewa tersedia (3 tunggal, 2 multi-unit).');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function assets(): array
    {
        return [
            // 1. Tunggal - lahan, menerima sewa sebagian
            [
                'kode_aset' => 'DUMMY-001',
                'nama_objek' => '[Dummy] Lahan Strategis Jl. Soekarno-Hatta',
                'slug' => 'dummy-lahan-strategis-soekarno-hatta',
                'bentuk_objek' => 'Tanah',
                'tipe_aset' => 'tunggal',
                'terima_sewa_sebagian' => true,
                'status_pengelola' => 'PENGELOLA',
                'luas_tanah' => 1000,
                'luas_bangunan' => 0,
                'alamat' => 'Jl. Soekarno-Hatta No. 100, Kecamatan Bandung Kidul',
                'kabupaten_kota' => 'Kota Bandung',
                'latitude' => -6.9418,
                'longitude' => 107.6456,
                'status_ketersediaan' => 'tersedia',
                'estimasi_tarif_tahunan' => 120000000,
                'peruntukan' => 'Parkir, Pergudangan Ringan, Kios Semi Permanen, Area Usaha Terbuka',
                'deskripsi' => 'Lahan datar 1.000 m² di tepi jalan arteri dengan akses kendaraan besar. Dapat disewa sebagian (misalnya 250-500 m²); luas yang disetujui dan tarif ditetapkan petugas UPTD. Data dummy untuk pengujian alur.',
                'foto_utama' => self::PHOTOS['lahan'][0],
                'foto_galeri' => self::PHOTOS['lahan'],
                'fasilitas' => ['Akses jalan arteri', 'Listrik tersedia', 'Pagar keliling', 'Area parkir luas'],
                'is_featured' => true,
            ],
            // 2. Tunggal - gedung serbaguna
            [
                'kode_aset' => 'DUMMY-002',
                'nama_objek' => '[Dummy] Gedung Serbaguna Pakuan',
                'slug' => 'dummy-gedung-serbaguna-pakuan',
                'bentuk_objek' => 'Gedung',
                'tipe_aset' => 'tunggal',
                'terima_sewa_sebagian' => false,
                'status_pengelola' => 'PENGELOLA',
                'luas_tanah' => 1200,
                'luas_bangunan' => 850,
                'alamat' => 'Jl. Pakuan Raya No. 25, Kecamatan Bogor Tengah',
                'kabupaten_kota' => 'Kota Bogor',
                'latitude' => -6.5944,
                'longitude' => 106.7892,
                'status_ketersediaan' => 'tersedia',
                'estimasi_tarif_tahunan' => 285000000,
                'peruntukan' => 'Gedung Pertemuan, Pelatihan, Perkantoran, Pusat Kegiatan Komunitas',
                'deskripsi' => 'Gedung dua lantai dengan aula utama berkapasitas 400 orang, ruang rapat, dan dapur. Disewa utuh. Data dummy untuk pengujian alur.',
                'foto_utama' => self::PHOTOS['gedung'][0],
                'foto_galeri' => self::PHOTOS['gedung'],
                'fasilitas' => ['Aula 400 orang', 'AC sentral', 'Genset', 'Toilet umum', 'Area parkir 40 mobil'],
                'is_featured' => true,
            ],
            // 3. Tunggal - rumah dinas / bangunan kantor lama
            [
                'kode_aset' => 'DUMMY-003',
                'nama_objek' => '[Dummy] Eks Kantor Dinas Jl. Siliwangi',
                'slug' => 'dummy-eks-kantor-dinas-siliwangi',
                'bentuk_objek' => 'Tanah dan bangunan',
                'tipe_aset' => 'tunggal',
                'terima_sewa_sebagian' => false,
                'status_pengelola' => 'PENGELOLA',
                'luas_tanah' => 650,
                'luas_bangunan' => 420,
                'alamat' => 'Jl. Siliwangi No. 12, Kecamatan Kejaksan',
                'kabupaten_kota' => 'Kota Cirebon',
                'latitude' => -6.7063,
                'longitude' => 108.5571,
                'status_ketersediaan' => 'tersedia',
                'estimasi_tarif_tahunan' => 96000000,
                'peruntukan' => 'Kantor Cabang, Klinik, Lembaga Pendidikan, Kafe',
                'deskripsi' => 'Bangunan eks kantor dinas bergaya kolonial di pusat kota, kondisi baik. Disewa utuh. Data dummy untuk pengujian alur.',
                'foto_utama' => self::PHOTOS['rumah'][0],
                'foto_galeri' => self::PHOTOS['rumah'],
                'fasilitas' => ['Listrik 33.000 VA', 'Air PDAM', 'Halaman depan', 'Garasi'],
                'is_featured' => false,
            ],
            // 4. Multi-unit - kompleks ruko
            [
                'kode_aset' => 'DUMMY-004',
                'nama_objek' => '[Dummy] Kompleks Ruko Harapan Indah',
                'slug' => 'dummy-kompleks-ruko-harapan-indah',
                'bentuk_objek' => 'Ruko',
                'tipe_aset' => 'kompleks_multi_unit',
                'terima_sewa_sebagian' => false,
                'site_plan_type' => 'none',
                'status_pengelola' => 'PENGELOLA',
                'luas_tanah' => 1500,
                'luas_bangunan' => 2400,
                'alamat' => 'Jl. Harapan Indah Boulevard Blok A, Kecamatan Medan Satria',
                'kabupaten_kota' => 'Kota Bekasi',
                'latitude' => -6.1783,
                'longitude' => 106.9892,
                'status_ketersediaan' => 'tersedia',
                'estimasi_tarif_tahunan' => 60000000,
                'peruntukan' => 'Pertokoan, Perkantoran, Kuliner, Jasa',
                'deskripsi' => 'Kompleks enam ruko dua lantai di koridor niaga yang ramai. Setiap ruko dapat disewa terpisah; pemohon memilih unit pada daftar unit. Data dummy untuk pengujian alur.',
                'foto_utama' => self::PHOTOS['ruko'][0],
                'foto_galeri' => self::PHOTOS['ruko'],
                'fasilitas' => ['Parkir bersama', 'Listrik per unit', 'Rolling door', 'Keamanan 24 jam'],
                'is_featured' => true,
                'units' => [
                    $this->unit('A-01', 'Blok A', 'hook', 'Hook / Sudut', 90, 180, 85000000, self::PHOTOS['ruko']),
                    $this->unit('A-02', 'Blok A', 'premium', 'Premium', 70, 140, 65000000, self::PHOTOS['ruko']),
                    $this->unit('A-03', 'Blok A', 'premium', 'Premium', 70, 140, 65000000, self::PHOTOS['ruko']),
                    $this->unit('A-04', 'Blok A', 'basic', 'Basic', 60, 120, 52000000, self::PHOTOS['ruko']),
                    $this->unit('A-05', 'Blok A', 'basic', 'Basic', 60, 120, 52000000, self::PHOTOS['ruko']),
                    $this->unit('A-06', 'Blok A', 'hook', 'Hook / Sudut', 90, 180, 85000000, self::PHOTOS['ruko']),
                ],
            ],
            // 5. Multi-unit - kios wisata
            [
                'kode_aset' => 'DUMMY-005',
                'nama_objek' => '[Dummy] Sentra Kios Wisata Lembang',
                'slug' => 'dummy-sentra-kios-wisata-lembang',
                'bentuk_objek' => 'Ruko',
                'tipe_aset' => 'kompleks_multi_unit',
                'terima_sewa_sebagian' => false,
                'site_plan_type' => 'none',
                'status_pengelola' => 'PENGELOLA',
                'luas_tanah' => 900,
                'luas_bangunan' => 480,
                'alamat' => 'Jl. Raya Lembang No. 77, Kecamatan Lembang',
                'kabupaten_kota' => 'Kabupaten Bandung Barat',
                'latitude' => -6.8118,
                'longitude' => 107.6177,
                'status_ketersediaan' => 'tersedia',
                'estimasi_tarif_tahunan' => 18000000,
                'peruntukan' => 'Kuliner, Oleh-oleh, Kerajinan, UMKM',
                'deskripsi' => 'Delapan kios di jalur wisata Lembang dengan arus pengunjung tinggi akhir pekan. Setiap kios disewa terpisah, cocok untuk UMKM. Data dummy untuk pengujian alur.',
                'foto_utama' => self::PHOTOS['kios'][0],
                'foto_galeri' => self::PHOTOS['kios'],
                'fasilitas' => ['Area parkir wisata', 'Listrik per kios', 'Toilet umum', 'Pujasera'],
                'is_featured' => false,
                'units' => [
                    $this->unit('K-01', 'Deretan Depan', 'depan', 'Deretan Depan', 30, 36, 30000000, self::PHOTOS['kios']),
                    $this->unit('K-02', 'Deretan Depan', 'depan', 'Deretan Depan', 30, 36, 30000000, self::PHOTOS['kios']),
                    $this->unit('K-03', 'Deretan Depan', 'depan', 'Deretan Depan', 30, 36, 30000000, self::PHOTOS['kios']),
                    $this->unit('K-04', 'Deretan Depan', 'depan', 'Deretan Depan', 30, 36, 30000000, self::PHOTOS['kios']),
                    $this->unit('K-05', 'Deretan Belakang', 'belakang', 'Deretan Belakang', 25, 18, 18000000, self::PHOTOS['kios']),
                    $this->unit('K-06', 'Deretan Belakang', 'belakang', 'Deretan Belakang', 25, 18, 18000000, self::PHOTOS['kios']),
                    $this->unit('K-07', 'Deretan Belakang', 'belakang', 'Deretan Belakang', 25, 18, 18000000, self::PHOTOS['kios']),
                    $this->unit('K-08', 'Deretan Belakang', 'belakang', 'Deretan Belakang', 25, 18, 18000000, self::PHOTOS['kios']),
                ],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $photos
     * @return array<string, mixed>
     */
    private function unit(string $nomor, string $blok, string $zona, string $label, float $luasTanah, float $luasBangunan, float $tarif, array $photos): array
    {
        return [
            'nomor_unit' => $nomor,
            'blok' => $blok,
            'kategori_zona' => $zona,
            'kategori_label' => $label,
            'luas_tanah' => $luasTanah,
            'luas_bangunan' => $luasBangunan,
            'tarif_tahunan' => $tarif,
            'status_ketersediaan' => 'tersedia',
            'foto_utama' => $photos[0],
            'foto_galeri' => $photos,
            'deskripsi' => "Unit {$nomor} ({$label}) – data dummy untuk pengujian alur.",
        ];
    }
}
