<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class ExamBrowserToken
{
    public static function read(Request $request, string $sessionKey, string $cookieKey): ?string
    {
        foreach ([$request->session()->get($sessionKey), $request->cookie($cookieKey)] as $token) {
            if (is_string($token) && preg_match('/^[a-zA-Z0-9]{64}$/D', $token)) {
                return $token;
            }
        }

        return null;
    }

    public static function remember(Request $request, string $sessionKey, string $cookieKey, string $token): void
    {
        $request->session()->put($sessionKey, $token);
        if ($request->cookie($cookieKey) !== $token) {
            Cookie::queue(
                $cookieKey, $token, 1440, '/', null,
                $request->isSecure() || (bool) config('session.secure'), true, false, 'lax',
            );
        }
    }
}
