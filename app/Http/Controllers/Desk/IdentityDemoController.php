<?php

namespace App\Http\Controllers\Desk;

use App\Enums\IdentityOutcome;
use App\Enums\Modality;
use App\Http\Controllers\Concerns\ReadsCaptureSlots;
use App\Http\Controllers\Controller;
use App\Models\BiometricEnrolment;
use App\Models\User;
use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureRequest;
use App\Services\Biometrics\Capture\SimulatedDatasetSource;
use App\Services\Biometrics\DemoMatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class IdentityDemoController extends Controller
{
    use ReadsCaptureSlots;

    private const PERSON = 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    private const CHOICE = 'regex:/\A[a-z_]{1,20}\|[A-Za-z0-9][A-Za-z0-9-]{0,63}\z/';

    private const OWNER = 'demo-001';

    public const SCENARIOS = [
        'genuine' => ['label' => 'Genuine (demo-001 02)', 'person' => 'demo-001', 'sample' => '02', 'expect' => IdentityOutcome::Match],
        'impostor' => ['label' => 'Impostor (demo-002)', 'person' => 'demo-002', 'sample' => '01', 'expect' => IdentityOutcome::NoMatch],
        'poor' => ['label' => 'Poor quality', 'person' => 'demo-001', 'sample' => 'poor-blur', 'expect' => IdentityOutcome::Retry],
    ];

    public function index(Request $request, SimulatedDatasetSource $dataset, DemoMatchService $demo)
    {
        if (! DemoMatchService::available()) {
            return view('desk.demo', ['available' => false]);
        }
        $f = $request->validate([
            'student' => ['nullable', 'string', 'max:40', 'regex:/\A[A-Za-z0-9\-_]+\z/'],
            'fp_person' => ['nullable', 'string', self::PERSON],
            'iris_person' => ['nullable', 'string', self::PERSON],
            'scenario' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::SCENARIOS))],
        ]);

        return $this->page($dataset, $demo, $f);
    }

    public function run(Request $request, SimulatedDatasetSource $dataset, DemoMatchService $demo)
    {
        abort_unless(DemoMatchService::available(), 403, 'The identity match demo works only in simulation mode.');
        $data = $request->validate(array_replace($this->captureRules(), [
            'student' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9\-_]+\z/'],
            'fp_person' => ['required', 'string', self::PERSON],
            'iris_person' => ['required', 'string', self::PERSON],
            'scenario' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::SCENARIOS))],
            'slots.finger.sample' => ['required', 'string', self::CHOICE],
            'slots.eye.sample' => ['required', 'string', self::CHOICE],
            'slots.finger.upload' => ['prohibited'],
            'slots.eye.upload' => ['prohibited'],
        ]), ['slots.*.upload.prohibited' => 'The demo uses dataset images only.']);

        unset($data['slots']['finger']['position'], $data['slots']['eye']['position']);
        $slots = [];
        foreach (IdentityDeskController::SLOTS as $slot => $spec) {
            $slots[$slot] = array_replace($spec, ['position' => explode('|', $data['slots'][$slot]['sample'])[0]]);
        }
        $requests = $this->captureRequests($request, $slots, $data);

        $enrolment = $this->enrolments($demo)->firstWhere('student_reference', $data['student']);
        abort_unless($enrolment, 404);
        $result = $demo->run($enrolment, $request->user(), $requests['finger'], $requests['eye']);

        $expectation = null;
        $key = $data['scenario'] ?? null;
        $wanted = $key ? $this->scenario($key, $enrolment, $dataset) : null;
        if ($wanted && $wanted === [
            'fp_person' => $data['fp_person'], 'iris_person' => $data['iris_person'],
            'finger' => $data['slots']['finger']['sample'], 'eye' => $data['slots']['eye']['sample'],
        ]) {
            $expectation = ['label' => self::SCENARIOS[$key]['label'], 'expected' => self::SCENARIOS[$key]['expect'],
                'met' => self::SCENARIOS[$key]['expect'] === $result['overall']];
        }

        return response($this->page($dataset, $demo, $data + [
            'finger' => $data['slots']['finger']['sample'], 'eye' => $data['slots']['eye']['sample'],
        ], $result, $expectation))->header('Cache-Control', 'no-store, private');
    }

    public function image(SimulatedDatasetSource $dataset, string $modality, string $person, string $position, string $sample)
    {
        abort_unless(DemoMatchService::available(), 403);
        try {
            $capture = $dataset->capture(CaptureRequest::fromDataset(Modality::from($modality), $position, $person, $sample));
        } catch (CaptureException) {
            abort(404);
        }
        $type = getimagesizefromstring($capture->image())['mime'];
        abort_if($type === 'image/tiff', 415, 'Browsers cannot show TIFF images.');

        return response($capture->image(), 200, ['Content-Type' => $type, 'Cache-Control' => 'no-store, private']);
    }

    private function page(SimulatedDatasetSource $dataset, DemoMatchService $demo, array $state, ?array $result = null, ?array $expectation = null)
    {
        $enrolments = $this->enrolments($demo);
        $names = User::whereIn('_id', $enrolments->pluck('student_id')->all())->get()->mapWithKeys(fn (User $u) => [(string) $u->getKey() => $u->name]);
        $scenario = $state['scenario'] ?? null;
        $enrolment = $enrolments->firstWhere('student_reference', $state['student'] ?? null);

        $problem = null;
        if ($scenario && $result === null) {
            $usable = fn (BiometricEnrolment $e) => $this->scenario($scenario, $e, $dataset) !== null;
            $enrolment = $enrolment && $usable($enrolment) ? $enrolment : $enrolments->first($usable);
            if ($enrolment) {
                $state = array_replace($state, $this->scenario($scenario, $enrolment, $dataset));
            } else {
                $problem = 'This scenario needs a student enrolled with the '.self::OWNER.' "01" images, and the demonstration dataset. See docs/DEMO.md.';
            }
        }
        $enrolment ??= $enrolments->first();
        $positions = $enrolment?->positions ?? [];

        $panels = [];
        foreach (IdentityDeskController::SLOTS as $slot => $spec) {
            $modality = $spec['modality'];
            $key = $modality === Modality::Iris ? 'iris_person' : 'fp_person';
            $person = $state[$key] ?? '';
            $images = $person === '' ? [] : array_values(array_filter($dataset->captures($modality, $person),
                fn (array $i) => in_array($modality->value.':'.$i['position'], $positions, true)));
            $offered = array_map(fn (array $i) => $i['position'].'|'.$i['sample'], $images);
            $selected = $state[$slot] ?? '';
            $panels[$slot] = $spec + [
                'person' => $person, 'images' => $images,
                'positions' => array_values(array_unique(array_column($images, 'position'))),
                'selected' => in_array($selected, $offered, true) ? $selected : '',
                'enrolled' => $this->enrolledImages($enrolment, $modality, $dataset),
            ];
        }

        return view('desk.demo', [
            'available' => true,
            'students' => $enrolments->map(fn (BiometricEnrolment $e) => ['reference' => $e->student_reference, 'name' => $names[$e->student_id] ?? 'Unknown']),
            'enrolment' => $enrolment,
            'panels' => $panels,
            'fpPeople' => $dataset->persons(Modality::Fingerprint),
            'irisPeople' => $dataset->persons(Modality::Iris),
            'scenario' => $scenario,
            'problem' => $problem,
            'result' => $result,
            'expectation' => $expectation,
        ]);
    }

    private function enrolments(DemoMatchService $demo): Collection
    {
        return BiometricEnrolment::orderBy('student_reference')->limit(200)->get()
            ->filter(fn (BiometricEnrolment $e) => $demo->blocker($e) === null)->values();
    }

    private function enrolledImages(?BiometricEnrolment $enrolment, Modality $modality, SimulatedDatasetSource $dataset): array
    {
        $sources = collect($enrolment?->dataset_sources ?? [])->keyBy('key');
        $images = [];
        foreach ($enrolment?->positions ?? [] as $key) {
            [$kind, $position] = explode(':', $key, 2);
            if ($kind !== $modality->value) {
                continue;
            }
            $source = $sources->get($key);
            $present = $source && collect($dataset->captures($modality, $source['person']))
                ->contains(fn (array $i) => $i['position'] === $position && $i['sample'] === $source['sample']);
            $images[] = ['position' => $position, 'person' => $present ? $source['person'] : null, 'sample' => $present ? $source['sample'] : null];
        }

        return $images;
    }

    private function scenario(string $key, BiometricEnrolment $enrolment, SimulatedDatasetSource $dataset): ?array
    {
        $scenario = self::SCENARIOS[$key];
        $sources = collect($enrolment->dataset_sources ?? []);
        if ($sources->count() !== count($enrolment->positions) || $sources->contains(fn (array $s) => $s['person'] !== self::OWNER)) {
            return null;
        }
        $values = ['fp_person' => $scenario['person'], 'iris_person' => $scenario['person']];
        foreach (IdentityDeskController::SLOTS as $slot => $spec) {
            $modality = $spec['modality'];
            $offered = array_map(fn (array $i) => $i['position'].'|'.$i['sample'], $dataset->captures($modality, $scenario['person']));
            $choice = collect($enrolment->positions)
                ->filter(fn (string $k) => str_starts_with($k, $modality->value.':'))
                ->map(fn (string $k) => explode(':', $k, 2)[1].'|'.$scenario['sample'])
                ->first(fn (string $c) => in_array($c, $offered, true));
            if (! $choice) {
                return null;
            }
            $values[$slot] = $choice;
        }

        return $values;
    }
}
