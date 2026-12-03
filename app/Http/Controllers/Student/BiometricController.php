<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\BiometricEnrolment;
use App\Models\IdentityCheck;
use App\Models\User;
use App\Services\Biometrics\EnrolmentService;
use Illuminate\Http\Request;

class BiometricController extends Controller
{
    public function show(Request $request)
    {
        $enrolment = BiometricEnrolment::forStudent((string) $request->user()->getKey());

        return view('student.biometrics', [
            'enrolment' => $enrolment,
            'enrolledBy' => $enrolment ? User::find($enrolment->enrolled_by)?->name : null,
            'checks' => IdentityCheck::where('student_id', (string) $request->user()->getKey())->orderByDesc('created_at')->limit(20)->get(),
        ]);
    }

    public function destroy(Request $request, EnrolmentService $enrolments)
    {
        $deleted = $enrolments->delete((string) $request->user()->getKey(), 'biometric.deleted', $request->user());

        return redirect()->route('student.biometrics.index')
            ->with('status', $deleted ? 'Your biometric templates were deleted.' : 'There were no templates to delete.');
    }
}
