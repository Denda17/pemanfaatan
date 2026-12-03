<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordResetController extends Controller
{
    /**
     * Tampilkan formulir permintaan tautan atur ulang kata sandi.
     */
    public function showForgot(): View
    {
        return view('pages.auth.forgot-password');
    }

    /**
     * Kirim tautan atur ulang. Jawaban selalu sama agar alamat email yang terdaftar tidak dapat ditebak.
     * Akun nonaktif tidak menerima tautan.
     */
    public function sendLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
        ]);

        Password::sendResetLink(['email' => $validated['email'], 'is_active' => true]);

        return back()->with('success', 'Jika alamat email tersebut terdaftar dan akunnya aktif, tautan untuk mengatur ulang kata sandi telah dikirim. Tautan berlaku 60 menit.');
    }

    /**
     * Tampilkan formulir kata sandi baru dari tautan email.
     */
    public function showReset(Request $request, string $token): View
    {
        return view('pages.auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->query('email'),
        ]);
    }

    /**
     * Simpan kata sandi baru. Pengguna diarahkan ke halaman masuk (tidak otomatis login), sama seperti pendaftaran.
     */
    public function reset(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi minimal terdiri dari 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $status = Password::reset(
            ['email' => $validated['email'], 'password' => $validated['password'], 'password_confirmation' => $request->input('password_confirmation'), 'token' => $validated['token'], 'is_active' => true],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password, // cast 'hashed' meng-hash nilai ini
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'Tautan atur ulang tidak valid atau sudah kedaluwarsa. Silakan minta tautan baru.',
            ]);
        }

        return redirect()->route('login')
            ->with('success', 'Kata sandi berhasil diubah. Silakan masuk dengan kata sandi baru Anda.')
            ->with('registered_email', $validated['email']);
    }
}
