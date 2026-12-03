<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Prevent 500 crashes from touch(): Utime failed on compiled Blade views when ownership differs between CLI and PHP-FPM
        set_error_handler(function (int $errno, string $errstr, ?string $errfile = null) {
            if (str_contains($errstr, 'touch(): Utime failed') || (str_contains($errstr, 'Utime failed') && str_contains($errfile ?? '', 'BladeCompiler'))) {
                return true;
            }

            return false;
        }, E_WARNING);

        $this->configureRateLimiting();

        ResetPassword::toMailUsing(fn (object $notifiable, string $token): MailMessage => (new MailMessage)
            ->subject('Atur Ulang Kata Sandi - SIP-BMD Jabar')
            ->greeting('Halo, '.$notifiable->name.'!')
            ->line('Kami menerima permintaan untuk mengatur ulang kata sandi akun Anda.')
            ->action('Atur Ulang Kata Sandi', route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()]))
            ->line('Tautan ini berlaku 60 menit dan hanya dapat dipakai sekali.')
            ->line('Jika Anda tidak merasa memintanya, abaikan email ini. Kata sandi Anda tidak berubah.')
            ->salutation('UPTD Pengamanan dan Pemanfaatan Aset Jabar'));
    }

    /**
     * Batas permintaan untuk jalur autentikasi, pengajuan, dan unggah dokumen.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(5)->by('login|'.mb_strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by('login-ip|'.$request->ip()),
        ]);

        RateLimiter::for('password-reset', fn (Request $request): array => [
            Limit::perMinutes(10, 3)->by('password-reset|'.mb_strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perHour(20)->by('password-reset-ip|'.$request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request): array => [
            Limit::perMinutes(10, 5)->by('register|'.$request->ip()),
            Limit::perDay(30)->by('register-day|'.$request->ip()),
        ]);

        RateLimiter::for('booking-submit', fn (Request $request): Limit => Limit::perHour(10)
            ->by('booking|'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('uploads', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('upload|'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('document-access', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('doc-access|'.($request->user()?->id ?? $request->ip())));
    }
}
