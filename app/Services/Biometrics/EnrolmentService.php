<?php

namespace App\Services\Biometrics;

use App\Enums\Modality;
use App\Models\BiometricEnrolment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureRequest;
use App\Services\Biometrics\Capture\CaptureSource;
use App\Services\Notifier;
use Illuminate\Validation\ValidationException;
use MongoDB\Driver\Exception\BulkWriteException;

class EnrolmentService
{
    public function __construct(private BiometricClient $client, private TemplateVault $vault) {}

    public function enrol(User $student, string $studentReference, User $issuer, array $requests, bool $consented): BiometricEnrolment
    {
        $studentId = (string) $student->getKey();
        $reject = function (string $reason, array $errors, array $meta = []) use ($studentReference, $issuer): never {
            AuditLogger::log('biometric.enrolment_rejected', 'student', $studentReference, ['reason' => $reason] + $meta, $issuer);
            throw ValidationException::withMessages($errors);
        };

        if (! $consented) {
            $reject('no_consent', ['enrolment' => 'The student must consent before enrolment.']);
        }
        if (BiometricEnrolment::forStudent($studentId)) {
            $reject('already_enrolled', ['enrolment' => 'This student is already enrolled. The student must delete the existing templates first.']);
        }
        if (! $this->coversRequiredPositions($requests)) {
            $reject('missing_positions', ['enrolment' => 'Capture at least '.config('academiq.biometric.min_fingers').' different fingers and both eyes.']);
        }
        try {
            $this->vault->assertConfigured();
            $source = app(CaptureSource::class);
        } catch (BiometricUnavailable|CaptureException $e) {
            $reject('not_configured', ['enrolment' => $e->getMessage()]);
        }

        $templates = $images = $errors = $poor = $sources = [];
        $simulated = $source->simulated();
        foreach ($requests as $slot => $request) {
            try {
                $capture = $source->capture($request);
                $images[] = hash('sha256', $capture->image());
                if ($capture->origin === 'dataset') {
                    $sources[] = ['key' => $capture->modality->value.':'.$capture->position,
                        'person' => $request->personId, 'sample' => $request->sample];
                }
                $templates[] = [
                    'modality' => $capture->modality->value,
                    'position' => $capture->position,
                    'template' => $capture->modality === Modality::Fingerprint
                        ? $this->client->fingerprintTemplate($capture->image())
                        : $this->client->irisTemplate($capture->image(), $capture->position),
                ];
            } catch (CaptureException $e) {
                $errors["slots.$slot"] = $e->getMessage();
            } catch (PoorCapture) {
                $errors["slots.$slot"] = 'Poor quality: capture this one again.';
                $poor[] = $request->modality->value.':'.$request->position;
            } catch (BiometricUnavailable $e) {
                $reject('service_unavailable', ['enrolment' => 'NOT CHECKED: '.$e->getMessage().' Nothing was saved.']);
            }
        }
        if ($errors) {
            $reject($poor ? 'poor_quality' : 'capture_failed', $errors + ['enrolment' => 'Nothing was saved. Fix the marked captures and submit again.'], $poor ? ['positions' => $poor] : []);
        }
        if (count(array_unique($images)) !== count($images)) {
            $reject('repeated_image', ['enrolment' => 'The same image was used twice. Each finger and eye needs its own capture.']);
        }

        $positions = array_map(fn (array $t) => $t['modality'].':'.$t['position'], $templates);
        $now = now();
        try {
            $enrolment = BiometricEnrolment::create([
                'id' => BiometricEnrolment::idFor($studentId),
                'student_id' => $studentId,
                'student_reference' => $studentReference,
                'positions' => $positions,
                'dataset_sources' => $sources,
                'payload' => $this->vault->seal($studentId, $templates),
                'simulated' => $simulated,
                'consent_at' => $now,
                'enrolled_at' => $now,
                'expires_at' => $now->copy()->addDays(max(1, config('academiq.biometric.retention_days'))),
                'enrolled_by' => (string) $issuer->getKey(),
            ]);
        } catch (BulkWriteException) {
            $reject('already_enrolled', ['enrolment' => 'This student is already enrolled.']);
        }

        AuditLogger::log('biometric.enrolled', 'student', $studentReference, ['positions' => $positions, 'simulated' => $simulated], $issuer);
        Notifier::send($studentId, 'biometric.enrolled', 'Biometric templates enrolled',
            'Your fingerprint and iris templates were enrolled. You can review or delete them at any time.', route('student.biometrics.index'));

        return $enrolment;
    }

    public function delete(string $studentId, string $action, ?User $actor = null): bool
    {
        $enrolment = BiometricEnrolment::forStudent($studentId);
        if (! $enrolment) {
            return false;
        }
        $reference = $enrolment->student_reference;
        $positions = $enrolment->positions;
        $enrolment->delete();
        AuditLogger::log($action, 'student', $reference, ['positions' => $positions], $actor);

        return true;
    }

    private function coversRequiredPositions(array $requests): bool
    {
        $keys = array_map(fn (CaptureRequest $r) => $r->modality->value.':'.$r->position, array_values($requests));
        if (count(array_unique($keys)) !== count($keys)) {
            return false;
        }
        $fingers = count(array_filter($keys, fn (string $k) => str_starts_with($k, 'fingerprint:')));

        return $fingers >= config('academiq.biometric.min_fingers')
            && ! array_diff(['iris:left', 'iris:right'], $keys);
    }
}
