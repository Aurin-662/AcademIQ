<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\EmployerProfile;
use App\Models\User;
use App\Services\Accounts\StudentAccounts;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190'], 'password' => ['required', 'string', 'max:200']]);
        $email = Str::lower($data['email']);
        $key = 'login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            AuditLogger::log('auth.login_throttled', 'user', $email);
            throw ValidationException::withMessages(['email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }

        $user = User::where('email', $email)->first();
        $ok = $user && $user->is_active && Auth::attempt(['email' => $email, 'password' => $data['password']], $request->boolean('remember'));

        if (! $ok) {
            RateLimiter::hit($key, 300);
            AuditLogger::log('auth.login_failed', 'user', $email);
            throw ValidationException::withMessages(['email' => 'These credentials do not match an active account.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        AuditLogger::log('auth.login', 'user', (string) Auth::id());

        return redirect()->intended(Auth::user()->roleEnum()->home());
    }

    public function register(Request $request, StudentAccounts $students)
    {
        $student = $request->input('role') === Role::Student->value;
        $rules = [
            'role' => ['required', Rule::in(Role::selfRegistrable())],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string', 'min:'.config('academiq.password_min'), 'max:200', 'confirmed'],
        ];
        $rules += $student
            ? ['student_reference' => StudentAccounts::rollRules(), 'department' => StudentAccounts::departmentRules()]
            : ['company_name' => ['required', 'string', 'max:160']];
        $data = $request->validate($rules, StudentAccounts::messages());
        $data['email'] = Str::lower($data['email']);

        if ($student) {
            $expected = StudentAccounts::kuetEmail($data['name'], $data['student_reference']);
            if ($expected === null || $data['email'] !== $expected) {
                throw ValidationException::withMessages(['email' => $expected === null
                    ? 'Write your name in English letters, so your KUET address can be checked.'
                    : "Use your KUET student address. For this name and roll it is $expected."]);
            }
        } elseif (StudentAccounts::isStudentDomain($data['email'])) {
            throw ValidationException::withMessages(['email' => 'Student addresses can only be used for student accounts.']);
        }
        if (User::where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => 'An account with this email already exists. Sign in or reset the password.']);
        }

        if ($student) {
            $user = $students->create($data, selfRegistered: true);
        } else {
            $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $user->role = $data['role'];
            $user->is_active = true;
            $user->save();
            EmployerProfile::create(['user_id' => (string) $user->getKey(), 'company_name' => $data['company_name']]);
        }

        AuditLogger::log('auth.register', 'user', (string) $user->getKey(), ['role' => $user->role], $user);
        Auth::login($user);
        $request->session()->regenerate();

        return redirect($user->roleEnum()->home());
    }

    public function logout(Request $request)
    {
        AuditLogger::log('auth.logout', 'user', (string) Auth::id());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
