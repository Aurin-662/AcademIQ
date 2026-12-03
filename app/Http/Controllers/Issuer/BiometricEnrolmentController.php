<?php

namespace App\Http\Controllers\Issuer;

use App\Enums\Modality;
use App\Http\Controllers\Concerns\ReadsCaptureSlots;
use App\Http\Controllers\Controller;
use App\Models\BiometricEnrolment;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use App\Services\Biometrics\Capture\SimulatedDatasetSource;
use App\Services\Biometrics\EnrolmentService;
use App\Services\Credentials\IssuerAuthorizer;
use Illuminate\Http\Request;

class BiometricEnrolmentController extends Controller
{
    use ReadsCaptureSlots;

    public const SLOTS = [
        'finger1' => ['modality' => Modality::Fingerprint, 'position' => null, 'label' => 'Finger 1'],
        'finger2' => ['modality' => Modality::Fingerprint, 'position' => null, 'label' => 'Finger 2'],
        'eye_left' => ['modality' => Modality::Iris, 'position' => 'left', 'label' => 'Left eye'],
        'eye_right' => ['modality' => Modality::Iris, 'position' => 'right', 'label' => 'Right eye'],
    ];

    public function index(Request $request)
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/']]);
        $query = StudentReference::where('account_status', 'active')->orderBy('student_reference');
        if (! empty($f['q'])) {
            $query->where('student_reference', 'like', $f['q'].'%');
        }
        $students = $query->paginate(25)->withQueryString();
        $ids = $students->pluck('user_id')->all();

        return view('issuer.biometrics.index', [
            'students' => $students,
            'names' => User::whereIn('_id', $ids)->get()->mapWithKeys(fn (User $u) => [(string) $u->getKey() => $u->name]),
            'enrolled' => BiometricEnrolment::whereIn('student_id', $ids)->get(['student_id', 'enrolled_at'])->keyBy('student_id'),
            'q' => $f['q'] ?? '',
        ]);
    }

    public function create(Request $request, IssuerAuthorizer $authorizer, SimulatedDatasetSource $dataset, string $ref)
    {
        $authorizer->authorize($request->user(), 'biometric.enrol');
        [$student, $record] = $this->student($ref);
        $f = $request->validate(['fp_person' => ['nullable', 'string', 'max:64'], 'iris_person' => ['nullable', 'string', 'max:64']]);
        $simulation = config('academiq.biometric.capture_mode') === 'simulation';
        $fpPerson = $f['fp_person'] ?? '';
        $irisPerson = $f['iris_person'] ?? '';

        return view('issuer.biometrics.create', [
            'student' => $student,
            'ref' => $record->student_reference,
            'department' => StudentProfile::where('student_reference', $ref)->value('department'),
            'enrolment' => BiometricEnrolment::forStudent((string) $student->getKey()),
            'slots' => self::SLOTS,
            'simulation' => $simulation,
            'fpPeople' => $simulation ? $dataset->persons(Modality::Fingerprint) : [],
            'irisPeople' => $simulation ? $dataset->persons(Modality::Iris) : [],
            'fpPerson' => $fpPerson,
            'irisPerson' => $irisPerson,
            'fpImages' => $simulation && $fpPerson !== '' ? $dataset->captures(Modality::Fingerprint, $fpPerson) : [],
            'irisImages' => $simulation && $irisPerson !== '' ? $dataset->captures(Modality::Iris, $irisPerson) : [],
        ]);
    }

    public function store(Request $request, IssuerAuthorizer $authorizer, EnrolmentService $enrolments, string $ref)
    {
        $authorizer->authorize($request->user(), 'biometric.enrol');
        [$student, $record] = $this->student($ref);
        $data = $request->validate($this->captureRules() + ['consent' => ['nullable', 'boolean']]);
        $requests = $this->captureRequests($request, self::SLOTS, $data);

        $enrolments->enrol($student, $record->student_reference, $request->user(), $requests,
            $request->boolean('consent'));

        return redirect()->route('issuer.biometrics.index')->with('status', 'Templates enrolled for '.$record->student_reference.'. No images were stored.');
    }

    private function student(string $ref): array
    {
        $record = StudentReference::where('student_reference', $ref)->where('account_status', 'active')->first();
        $student = $record ? User::find($record->user_id) : null;
        abort_unless($student && $student->is_active && $student->hasRole('student'), 404);

        return [$student, $record];
    }
}
