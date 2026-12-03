<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class GuardPassword
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($request->hasSession()) {
            $known = $request->session()->get(self::key($user));
            if ($known !== null && ! hash_equals($known, self::fingerprint($user))) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with('status', 'Your password was changed. Sign in again.');
            }
            self::remember($request, $user);
        }
        if ($user->must_change_password && ! $request->routeIs('account.password', 'account.password.update', 'logout')) {
            return redirect()->route('account.password');
        }

        return $next($request);
    }

    public static function remember(Request $request, User $user): void
    {
        $request->session()->put(self::key($user), self::fingerprint($user));
    }

    private static function key(User $user): string
    {
        return 'password_seen.'.$user->getKey();
    }

    private static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }
}
