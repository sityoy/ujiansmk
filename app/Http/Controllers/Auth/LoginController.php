<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'login.required' => 'Email, NISN, atau NIS wajib diisi.',
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        $login = trim($validated['login']);
        $user = User::query()
            ->where('email', Str::lower($login))
            ->orWhere('username', $login)
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return back()
                ->withErrors(['login' => 'Email/NISN/NIS, kata sandi, atau status akun tidak sesuai.'])
                ->onlyInput('login');
        }

        $student = $user->role === UserRole::Student ? $user->student : null;
        if ($student && ! $student->is_active) {
            return back()->withErrors(['login' => $student->inactiveNotice()])->onlyInput('login');
        }
        if (! $user->is_active) {
            return back()->withErrors(['login' => 'Akun Anda sedang dinonaktifkan. Hubungi panitia ujian.'])->onlyInput('login');
        }

        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();

        if ($user->requiresPasswordChange()) {
            return redirect()->route('password.change')
                ->with('status', 'Silakan ganti password awal sebelum menggunakan sistem.');
        }

        return redirect()->intended(route('dashboard'))
            ->with('status', 'Selamat datang di sistem ujian sekolah.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $mobile = str_contains($request->userAgent() ?? '', ' SISMobile/');

        return redirect()->route('login', $mobile ? ['sis_mobile_logout' => '1'] : [])
            ->with('status', 'Anda telah keluar dengan aman.');
    }
}
