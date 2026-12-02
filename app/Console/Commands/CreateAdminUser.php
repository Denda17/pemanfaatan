<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateAdminUser extends Command
{
    /**
     * @var string
     */
    protected $signature = 'user:create-admin
        {email : Alamat email admin baru}
        {--name= : Nama lengkap admin}
        {--password= : Kata sandi (jika kosong, dibuat acak dan ditampilkan sekali)}
        {--kepala : Tetapkan sebagai Kepala UPTD (menggantikan Kepala sebelumnya)}';

    /**
     * @var string
     */
    protected $description = 'Membuat akun administrator baru (hanya dapat dijalankan dari server/CLI)';

    public function handle(): int
    {
        $name = (string) ($this->option('name') ?: 'Administrator');
        $generatedPassword = null;
        $password = $this->option('password');

        if (blank($password)) {
            $generatedPassword = Str::password(20, symbols: false);
            $password = $generatedPassword;
        }

        $validator = Validator::make(
            ['email' => $this->argument('email'), 'password' => $password],
            ['email' => ['required', 'email', 'max:255', 'unique:users,email'], 'password' => ['required', 'string', 'min:12']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $this->argument('email'),
            'password' => $password,
            'role' => 'admin',
            'is_active' => true,
            'email_verified_at' => now(),
        ])->save();

        if ($this->option('kepala')) {
            $user->makeKepalaUptd();
        }

        $this->info("Admin dibuat: {$user->email} (ID {$user->id})".($this->option('kepala') ? ' sebagai Kepala UPTD' : ''));

        if ($generatedPassword !== null) {
            $this->line("Kata sandi sementara (ditampilkan sekali): {$generatedPassword}");
        }

        return self::SUCCESS;
    }
}
