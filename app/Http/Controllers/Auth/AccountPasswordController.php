<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\GuardPassword;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AccountPasswordController extends Controller
{
    public function edit()
    {
        return view('account.password');
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200', 'current_password'],
            'password' => ['required', 'string', 'min:'.config('academiq.password_min'), 'max:200', 'confirmed', 'different:current_password'],
        ]);
        $user = $request->user();
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60), 'must_change_password' => false])->save();
        Password::deleteToken($user);
        $request->session()->regenerate();
        GuardPassword::remember($request, $user);
        AuditLogger::log('auth.password_changed', 'user', (string) $user->getKey());

        return redirect($user->roleEnum()->home())->with('status', 'Password changed. Other sessions are signed out.');
    }
}
