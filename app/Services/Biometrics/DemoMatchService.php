<?php

namespace App\Services\Biometrics;

use App\Enums\IdentityOutcome;
use App\Models\BiometricEnrolment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureRequest;
use App\Services\Biometrics\Capture\CaptureSource;

class DemoMatchService
{
    public function __construct(private BiometricClient $client, private TemplateVault $vault) {}

    public static function available(): bool
    {
        return config('academiq.biometric.capture_mode') === 'simulation';
    }

    public function blocker(?BiometricEnrolment $enrolment): ?string
    {
        return match (true) {
            ! self::available() => 'The demo works only in simulation mode.',
            $enrolment === null => 'This student has no biometric templates.',
            ! $enrolment->simulated => 'This enrolment was not made in simulation mode, so the demo does not use it.',
            $enrolment->isExpired() => 'The stored templates are past their retention date.',
            default => null,
        };
    }

    public function run(BiometricEnrolment $enrolment, User $actor, CaptureRequest $finger, CaptureRequest $eye): array
    {
        $probe = [
            'fingerprint' => $finger->position.' '.$finger->personId.'/'.$finger->sample,
            'iris' => $eye->position.' '.$eye->personId.'/'.$eye->sample,
        ];
        $notChecked = function (string $detail, string $reason) use ($enrolment, $actor, $probe): array {
            $this->audit($enrolment, $actor, $probe, IdentityOutcome::NotChecked, ['reason' => $reason]);

            return ['overall' => IdentityOutcome::NotChecked, 'sentence' => 'Nothing was compared', 'detail' => $detail, 'modalities' => []];
        };

        if ($reason = $this->blocker($enrolment)) {
            return $notChecked($reason, 'blocked');
        }
        foreach (['finger' => $finger, 'eye' => $eye] as $what => $request) {
            if (! in_array($request->modality->value.':'.$request->position, $enrolment->positions, true)) {
                return $notChecked("That $what was not enrolled for this student. Choose an enrolled one.", 'not_enrolled_position');
            }
        }

        $limits = config('academiq.biometric.match');
        $modalities = [];
        try {
            $source = app(CaptureSource::class);
            $captures = ['fingerprint' => $source->capture($finger), 'iris' => $source->capture($eye)];
            $stored = collect($this->vault->open($enrolment->student_id, $enrolment->payload))
                ->keyBy(fn (array $t) => $t['modality'].':'.$t['position']);

            foreach ($captures as $modality => $capture) {
                $isFinger = $modality === 'fingerprint';
                $candidate = $stored[$modality.':'.$capture->position]['template'];
                $threshold = (float) $limits[$isFinger ? 'fingerprint_min_score' : 'iris_max_distance'];
                try {
                    $value = $isFinger
                        ? $this->client->fingerprintScore($this->client->fingerprintTemplate($capture->image()), $candidate)
                        : $this->client->irisDistance($this->client->irisTemplate($capture->image(), $capture->position), $candidate);
                } catch (PoorCapture) {
                    $modalities[$modality] = ['outcome' => IdentityOutcome::Retry, 'value' => null, 'threshold' => $threshold];

                    continue;
                }
                $passed = $isFinger ? IdentityDecision::fingerprintPasses($value) : IdentityDecision::irisPasses($value);
                $modalities[$modality] = ['outcome' => $passed ? IdentityOutcome::Match : IdentityOutcome::NoMatch, 'value' => $value, 'threshold' => $threshold];
            }
        } catch (CaptureException $e) {
            return $notChecked($e->getMessage(), 'capture_failed');
        } catch (BiometricUnavailable $e) {
            return $notChecked($e->getMessage(), 'service_unavailable');
        }

        $retry = in_array(IdentityOutcome::Retry, array_column($modalities, 'outcome'), true);
        $overall = match (true) {
            $retry => IdentityOutcome::Retry,
            IdentityDecision::passes($modalities['fingerprint']['value'], $modalities['iris']['value']) => IdentityOutcome::Match,
            default => IdentityOutcome::NoMatch,
        };
        $this->audit($enrolment, $actor, $probe, $overall);

        return [
            'overall' => $overall,
            'sentence' => match ($overall) {
                IdentityOutcome::Match => 'Original owner confirmed',
                IdentityOutcome::NoMatch => 'Not the credential owner',
                default => 'Retake the capture',
            },
            'detail' => $retry ? 'A capture was too poor to use. At a real desk this does not use an attempt.' : null,
            'modalities' => $modalities,
        ];
    }

    private function audit(BiometricEnrolment $enrolment, User $actor, array $probe, IdentityOutcome $outcome, array $meta = []): void
    {
        AuditLogger::log('biometric.demo_run', 'student', $enrolment->student_reference,
            ['outcome' => $outcome->value, 'probe' => $probe, 'demo' => true, 'simulated' => true] + $meta, $actor);
    }
}
