<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * Tampilkan halaman pendaftaran akun pemohon.
     */
    public function showRegister(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('catalog.index');
        }

        return view('pages.auth.register');
    }

    /**
     * Proses pendaftaran akun baru bagi pemohon/calon mitra.
     */
    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['required', 'string', 'max:25'],
            'agree' => ['required', 'accepted'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.unique' => 'Alamat email ini sudah terdaftar. Silakan masuk menggunakan akun tersebut.',
            'password.required' => 'Kata sandi wajib diisi.',
            'password.min' => 'Kata sandi minimal terdiri dari 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'phone.required' => 'Nomor WhatsApp aktif wajib diisi untuk koordinasi survei lapangan.',
            'agree.required' => 'Pernyataan keabsahan data dan kepatuhan regulasi wajib disetujui.',
            'agree.accepted' => 'Pernyataan keabsahan data dan kepatuhan regulasi wajib disetujui.',
        ]);

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'], // Eloquent cast 'hashed' hashes this
            'phone' => $validated['phone'],
            'is_active' => true,
        ]);
        $user->forceFill(['role' => 'peminat'])->save();

        // Sesuai ketentuan: JANGAN langsung login. Arahkan ke halaman login agar user menginput ulang kredensial.
        return redirect()->route('login')
            ->with('success', 'Pendaftaran berhasil! Akun Anda telah siap. Silakan masuk menggunakan alamat email dan kata sandi yang baru saja Anda daftarkan.')
            ->with('registered_email', $user->email);
    }

    /**
     * Tampilkan formulir login terpadu (Pemohon & Admin).
     */
    public function showLogin(): View|RedirectResponse
    {
        if (Auth::check()) {
            if (Auth::user()->isAdmin()) {
                return redirect()->intended('/admin');
            }

            return redirect()->intended(route('booking.my'));
        }

        return view('pages.auth.login');
    }

    /**
     * Proses autentikasi login terpadu pengguna.
     * Mengarahkan admin ke dashboard admin dan pemohon ke halaman akunnya.
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        $lockKey = $this->loginLockKey($credentials['email'], $request->ip());
        $lockedUntil = (int) Cache::get($lockKey, 0);

        if ($lockedUntil > now()->timestamp) {
            return $this->lockedResponse($lockedUntil);
        }

        // Status nonaktif baru diberitahukan setelah kata sandi terbukti benar,
        // agar tebakan email tidak dapat membedakan akun yang ada atau nonaktif.
        if (Auth::validate(['email' => $credentials['email'], 'password' => $credentials['password']])) {
            $user = User::where('email', $credentials['email'])->first();

            if ($user && ! $user->is_active) {
                return back()->withErrors([
                    'email' => 'Akun Anda sedang dinonaktifkan oleh administrator. Silakan hubungi UPTD Pengamanan dan Pemanfaatan Aset Jabar.',
                ])->onlyInput('email');
            }
        }

        $remember = $request->boolean('remember');

        if (Auth::attempt(['email' => $credentials['email'], 'password' => $credentials['password'], 'is_active' => true], $remember)) {
            RateLimiter::clear($this->loginFailureKey($credentials['email'], $request->ip()));
            $request->session()->regenerate();
            $loggedInUser = Auth::user();

            // 1. Jika terdeteksi sebagai Admin UPTD -> arahkan ke dashboard admin
            if ($loggedInUser->isAdmin()) {
                return redirect()->intended('/admin')
                    ->with('success', 'Selamat datang di Panel Administrasi UPTD, '.$loggedInUser->name.'!');
            }

            // 2. Selain itu (Pemohon / Calon Mitra) -> arahkan ke akun masing-masing (Pengajuan Saya)
            return redirect()->intended(route('booking.my'))
                ->with('success', 'Selamat datang kembali, '.$loggedInUser->name.'! Anda dapat memantau permohonan atau mengajukan sewa aset.');
        }

        if ($lockedUntil = $this->recordFailedLogin($credentials['email'], $request->ip())) {
            return $this->lockedResponse($lockedUntil);
        }

        return back()->withErrors([
            'email' => 'Alamat email atau kata sandi yang Anda masukkan salah.',
        ])->onlyInput('email');
    }

    /** Gagal berturut-turut yang memicu penguncian, dan lamanya (menit). */
    private const LOGIN_MAX_FAILURES = 5;

    private const LOGIN_LOCK_MINUTES = 15;

    private function loginFailureKey(string $email, ?string $ip): string
    {
        return 'login-failures|'.mb_strtolower($email).'|'.$ip;
    }

    private function loginLockKey(string $email, ?string $ip): string
    {
        return 'login-lock|'.mb_strtolower($email).'|'.$ip;
    }

    /**
     * Catat percobaan gagal; setelah batas tercapai kunci kombinasi email dan IP selama 15 menit.
     * Penguncian per kombinasi mencegah orang lain mengunci akun korban dari alamat IP berbeda.
     *
     * @return int|null waktu (timestamp) kunci berakhir bila baru terkunci
     */
    private function recordFailedLogin(string $email, ?string $ip): ?int
    {
        $window = self::LOGIN_LOCK_MINUTES * 60;
        $failures = RateLimiter::hit($this->loginFailureKey($email, $ip), $window);

        if ($failures < self::LOGIN_MAX_FAILURES) {
            return null;
        }

        $until = now()->addMinutes(self::LOGIN_LOCK_MINUTES)->timestamp;
        Cache::put($this->loginLockKey($email, $ip), $until, $window);
        RateLimiter::clear($this->loginFailureKey($email, $ip));

        return $until;
    }

    private function lockedResponse(int $lockedUntil): RedirectResponse
    {
        $minutes = max(1, (int) ceil(($lockedUntil - now()->timestamp) / 60));

        return back()->withErrors([
            'email' => "Terlalu banyak percobaan masuk yang gagal. Demi keamanan, coba lagi dalam {$minutes} menit.",
        ])->onlyInput('email');
    }

    /**
     * Keluar dari sesi akun (Logout).
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')
            ->with('info', 'Anda telah berhasil keluar dari sistem.');
    }
}
