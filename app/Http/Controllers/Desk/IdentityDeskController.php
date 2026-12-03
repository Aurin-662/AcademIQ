<?php

namespace App\Http\Controllers\Desk;

use App\Enums\Modality;
use App\Http\Controllers\Concerns\ReadsCaptureSlots;
use App\Http\Controllers\Controller;
use App\Models\BiometricEnrolment;
use App\Models\IdentityCheck;
use App\Models\User;
use App\Services\Biometrics\Capture\SimulatedDatasetSource;
use App\Services\Biometrics\IdentityCheckService;
use Illuminate\Http\Request;

class IdentityDeskController extends Controller
{
    use ReadsCaptureSlots;

    public const SLOTS = [
        'finger' => ['modality' => Modality::Fingerprint, 'position' => null, 'label' => 'Fingerprint'],
        'eye' => ['modality' => Modality::Iris, 'position' => null, 'label' => 'Iris'],
    ];

    public function index()
    {
        $checks = IdentityCheck::where('status', 'pending')->orderBy('created_at')->paginate(25);

        return view('desk.index', [
            'checks' => $checks,
            'names' => User::whereIn('_id', $checks->pluck('student_id')->all())->get()->mapWithKeys(fn (User $u) => [(string) $u->getKey() => $u->name]),
        ]);
    }

    public function show(Request $request, IdentityCheckService $checks, SimulatedDatasetSource $dataset, string $checkId)
    {
        $check = IdentityCheck::where('check_id', $checkId)->firstOrFail();
        $f = $request->validate(['fp_person' => ['nullable', 'string', 'max:64'], 'iris_person' => ['nullable', 'string', 'max:64']]);
        $simulation = config('academiq.biometric.capture_mode') === 'simulation';
        $enrolled = BiometricEnrolment::forStudent($check->student_id)?->positions ?? [];
        $slots = [];
        foreach (self::SLOTS as $slot => $spec) {
            $modality = $spec['modality'];
            $person = $f[$modality === Modality::Iris ? 'iris_person' : 'fp_person'] ?? '';
            $positions = array_values(array_filter($modality->positions(), fn (string $p) => in_array($modality->value.':'.$p, $enrolled, true)));
            $images = $simulation && $person !== '' ? $dataset->captures($modality, $person) : [];
            $slots[$slot] = $spec + [
                'positions' => $positions,
                'images' => array_values(array_filter($images, fn (array $i) => in_array($i['position'], $positions, true))),
            ];
        }

        return view('desk.check', [
            'check' => $check,
            'studentName' => User::find($check->student_id)?->name,
            'blocker' => $checks->blocker($check),
            'slots' => $slots,
            'simulation' => $simulation,
            'fpPeople' => $simulation ? $dataset->persons(Modality::Fingerprint) : [],
            'irisPeople' => $simulation ? $dataset->persons(Modality::Iris) : [],
            'fpPerson' => $f['fp_person'] ?? '',
            'irisPerson' => $f['iris_person'] ?? '',
        ]);
    }

    public function attempt(Request $request, IdentityCheckService $checks, string $checkId)
    {
        $check = IdentityCheck::where('check_id', $checkId)->firstOrFail();
        $data = $request->validate($this->captureRules());
        $requests = $this->captureRequests($request, self::SLOTS, $data);

        $result = $checks->attempt($check, $request->user(), $requests['finger'], $requests['eye']);

        return redirect()->route('desk.check', ['checkId' => $checkId] + array_filter([
            'fp_person' => $data['fp_person'] ?? null, 'iris_person' => $data['iris_person'] ?? null,
        ]))->with('identity_result', ['outcome' => $result->outcome->value, 'message' => $result->message]);
    }
}
