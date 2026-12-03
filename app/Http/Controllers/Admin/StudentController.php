<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use App\Services\Accounts\StudentAccounts;
use App\Services\AuditLogger;
use App\Services\Credentials\BulkImport;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    public function lookup(string $ref)
    {
        $s = StudentReference::where('student_reference', $ref)->where('account_status', 'active')->first();
        if (! $s) {
            return response()->json(['found' => false], 404);
        }
        $dept = StudentProfile::where('student_reference', $ref)->value('department');

        return response()->json(['found' => true, 'name' => User::find($s->user_id)?->name, 'department' => $dept, 'unconfirmed' => $s->isUnconfirmed(),
            'programme_code' => $dept ? BulkImport::resolve('programmes', $dept) : null, 'wallet_ready' => ! empty($s->wallet_public_key)]);
    }

    public function index(Request $request)
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-_]+$/']]);
        $query = StudentReference::orderBy('created_at', 'desc');
        if (! empty($f['q'])) {
            $query->where('student_reference', 'like', $f['q'].'%');
        }
        $students = $query->paginate(25)->withQueryString();

        return view('admin.students', [
            'students' => $students,
            'users' => User::whereIn('_id', $students->pluck('user_id')->all())->get()->keyBy(fn (User $u) => (string) $u->getKey()),
            'departments' => StudentProfile::whereIn('student_reference', $students->pluck('student_reference')->all())->pluck('department', 'student_reference'),
            'orphans' => $this->orphans(),
            'q' => $f['q'] ?? '',
        ]);
    }

    public function store(Request $request, StudentAccounts $accounts)
    {
        $request->merge(['email' => Str::lower((string) $request->string('email'))]);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'student_reference' => StudentAccounts::rollRules(),
            'department' => StudentAccounts::departmentRules(),
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:'.config('academiq.password_min'), 'max:200'],
        ], StudentAccounts::messages());
        $user = $accounts->create($d, selfRegistered: false);
        AuditLogger::log('admin.student_created', 'user', (string) $user->getKey(), ['student_reference' => $d['student_reference']]);

        return back()->with('status', 'Student account created for roll '.$d['student_reference'].'. Give the student the email and initial password.');
    }

    public function confirm(string $ref)
    {
        $record = StudentReference::where('student_reference', $ref)->firstOrFail();
        abort_unless($record->isUnconfirmed(), 422, 'Nothing to confirm.');
        $record->update(['confirmed_at' => now(), 'confirmed_by' => (string) auth()->id()]);
        AuditLogger::log('admin.student_confirmed', 'student', $ref);

        return back()->with('status', 'Roll '.$ref.' confirmed.');
    }

    public function attach(Request $request, StudentAccounts $accounts, User $user)
    {
        abort_unless($this->orphans()->contains(fn (User $u) => $u->is($user)), 404);
        $d = $request->validate(['student_reference' => StudentAccounts::rollRules(), 'department' => StudentAccounts::departmentRules()], StudentAccounts::messages());
        $accounts->attach($user, $d['student_reference'], (int) $d['department']);
        AuditLogger::log('admin.student_record_added', 'user', (string) $user->getKey(), ['student_reference' => $d['student_reference']]);

        return back()->with('status', 'Roll '.$d['student_reference'].' added to '.$user->email.'.');
    }

    private function orphans()
    {
        $linked = StudentReference::pluck('user_id')->all();

        return User::where('role', 'student')->get()->reject(fn (User $u) => in_array((string) $u->getKey(), $linked, true))->values();
    }
}
