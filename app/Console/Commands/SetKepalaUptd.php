<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SetKepalaUptd extends Command
{
    /**
     * @var string
     */
    protected $signature = 'user:set-kepala {email : Email admin aktif yang ditetapkan sebagai Kepala UPTD}';

    /**
     * @var string
     */
    protected $description = 'Menetapkan Kepala UPTD (hanya satu; jabatan sebelumnya dialihkan). Hanya dari CLI/server.';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('Pengguna tidak ditemukan.');

            return self::FAILURE;
        }

        if (! $user->isAdmin() || ! $user->is_active) {
            $this->error('Kepala UPTD harus berupa akun admin yang aktif.');

            return self::FAILURE;
        }

        $user->makeKepalaUptd();
        $this->info("{$user->email} kini menjadi Kepala UPTD.");

        return self::SUCCESS;
    }
}
