<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Accounts\StudentAccounts;
use App\Services\AuditLogger;
use App\Services\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index()
    {
        return view('admin.users', ['users' => User::orderBy('created_at', 'desc')->paginate(20), 'roles' => Role::cases()]);
    }

    public function store(Request $request, StudentAccounts $students)
    {
        $student = $request->input('role') === Role::Student->value;
        $request->merge(['email' => Str::lower((string) $request->string('email'))]);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(array_column(Role::cases(), 'value'))],
            'password' => ['required', 'string', 'min:'.config('academiq.password_min'), 'max:200'],
        ] + ($student ? ['student_reference' => StudentAccounts::rollRules(), 'department' => StudentAccounts::departmentRules()] : []),
            StudentAccounts::messages());
        if ($student) {
            $user = $students->create($d, selfRegistered: false);
        } else {
            $user = new User(['name' => $d['name'], 'email' => $d['email'], 'password' => $d['password']]);
            $user->role = $d['role'];
            $user->is_active = true;
            $user->must_change_password = true;
            $user->save();
        }
        AuditLogger::log('admin.user_created', 'user', (string) $user->getKey(), ['role' => $user->role]);

        return back()->with('status', 'Account created.');
    }

    public function resetPassword(Request $request, User $user)
    {
        abort_if($user->is(auth()->user()), 422, 'Use "Change password" for your own account.');
        $d = $request->validateWithBag('reset', ['password' => ['required', 'string', 'min:'.config('academiq.password_min'), 'max:200']]);
        $user->forceFill(['password' => $d['password'], 'remember_token' => Str::random(60), 'must_change_password' => true])->save();
        Password::deleteToken($user);
        AuditLogger::log('admin.password_reset', 'user', (string) $user->getKey());
        Notifier::send((string) $user->getKey(), 'account.password_reset', 'Password reset by KUET',
            'A KUET administrator set a temporary password for your account.', route('account.password'));

        return back()->with('status', 'Temporary password set for '.$user->email.'. Give it to the user; they must change it at the next sign-in.');
    }

    public function toggle(User $user)
    {
        abort_if($user->is(auth()->user()), 422, 'You cannot deactivate yourself.');
        $user->is_active = ! $user->is_active;
        $user->save();
        AuditLogger::log($user->is_active ? 'admin.user_activated' : 'admin.user_deactivated', 'user', (string) $user->getKey());

        return back()->with('status', 'Account updated.');
    }
}
