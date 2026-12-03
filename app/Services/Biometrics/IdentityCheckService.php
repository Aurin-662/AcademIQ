<?php

namespace App\Services\Biometrics;

use App\Enums\IdentityOutcome;
use App\Models\BiometricEnrolment;
use App\Models\EmployerProfile;
use App\Models\IdentityCheck;
use App\Models\StudentReference;
use App\Models\User;
use App\Models\VerificationToken;
use App\Services\AuditLogger;
use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureRequest;
use App\Services\Biometrics\Capture\CaptureSource;
use App\Services\Notifier;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IdentityCheckService
{
    private const CLAIM_MINUTES = 3;

    public function __construct(private BiometricClient $client, private TemplateVault $vault) {}

    public function request(User $employer, string $tokenId): IdentityCheck
    {
        $token = VerificationToken::where('token_id', $tokenId)->first();
        $record = $token?->isUsable() ? StudentReference::where('student_reference', $token->student_reference)->first() : null;
        if (! $record) {
            throw ValidationException::withMessages(['identity' => 'This token cannot be used.']);
        }
        $employerId = (string) $employer->getKey();
        $open = IdentityCheck::where('employer_id', $employerId)->where('token_id', $tokenId)->whereIn('status', ['pending', 'locked'])->first();
        if ($open) {
            return $open;
        }
        $company = EmployerProfile::where('user_id', $employerId)->value('company_name') ?: $employer->name;
        $check = IdentityCheck::create([
            'check_id' => 'IDC-'.Str::upper(Str::random(10)), 'token_id' => $tokenId,
            'student_id' => $record->user_id, 'student_reference' => $record->student_reference,
            'employer_id' => $employerId, 'company_name' => $company,
            'status' => 'pending', 'attempts' => 0, 'history' => [], 'reviews' => [],
            'claim' => null, 'claimed_until' => now()->subMinute(), 'decided_at' => null, 'simulated' => false,
        ]);
        AuditLogger::log('biometric.check_requested', 'identity_check', $check->check_id, ['token_id' => $tokenId], $employer);
        Notifier::send($record->user_id, 'biometric.check_requested', 'Identity check requested',
            "$company asked for a desk identity check. Please visit the KUET identity desk.", route('student.biometrics.index'));

        return $check;
    }

    public function blocker(IdentityCheck $check): ?string
    {
        if ($check->status !== 'pending') {
            return $check->status === 'locked' ? 'This request is locked and waits for KUET staff review.' : 'This request is closed.';
        }
        if (! VerificationToken::where('token_id', $check->token_id)->first()?->isUsable()) {
            return 'The token behind this request has expired or was revoked by the student.';
        }
        $enrolment = BiometricEnrolment::forStudent($check->student_id);
        if (! $enrolment) {
            return 'This student has no biometric templates. An issuer must enrol them first.';
        }

        return $enrolment->isExpired() ? 'The stored templates are past their retention date. The student must be enrolled again.' : null;
    }

    public function attempt(IdentityCheck $check, User $operator, CaptureRequest $finger, CaptureRequest $eye): AttemptResult
    {
        $check->refresh();
        if ($reason = $this->blocker($check)) {
            return $this->record($check, $operator, IdentityOutcome::NotChecked, $reason, 'blocked');
        }
        $claim = (string) Str::uuid();
        $claimed = IdentityCheck::where('check_id', $check->check_id)->where('status', 'pending')->where('claimed_until', '<', now())
            ->update(['claim' => $claim, 'claimed_until' => now()->addMinutes(self::CLAIM_MINUTES)]);
        if ($claimed !== 1) {
            return $this->record($check, $operator, IdentityOutcome::NotChecked, 'Another attempt on this request is in progress. Try again shortly.', 'busy');
        }
        try {
            return $this->compare($check->refresh(), $claim, $operator, $finger, $eye);
        } finally {
            IdentityCheck::where('check_id', $check->check_id)->where('claim', $claim)
                ->update(['claim' => null, 'claimed_until' => now()->subMinute()]);
        }
    }

    private function compare(IdentityCheck $check, string $claim, User $operator, CaptureRequest $finger, CaptureRequest $eye): AttemptResult
    {
        $notChecked = fn (string $message, string $reason) => $this->record($check, $operator, IdentityOutcome::NotChecked, $message, $reason);
        $enrolment = BiometricEnrolment::forStudent($check->student_id);
        foreach (['finger' => $finger, 'eye' => $eye] as $what => $request) {
            if (! in_array($request->modality->value.':'.$request->position, $enrolment?->positions ?? [], true)) {
                return $notChecked("That $what was not enrolled for this student. Choose an enrolled one.", 'not_enrolled_position');
            }
        }

        try {
            $source = app(CaptureSource::class);
            $captures = ['fingerprint' => $source->capture($finger), 'iris' => $source->capture($eye)];
            $stored = collect($this->vault->open($check->student_id, $enrolment->payload))
                ->keyBy(fn (array $t) => $t['modality'].':'.$t['position']);
        } catch (CaptureException $e) {
            return $notChecked($e->getMessage(), 'capture_failed');
        } catch (BiometricUnavailable $e) {
            return $notChecked($e->getMessage(), 'templates_unavailable');
        }

        $probes = $poor = [];
        try {
            foreach ($captures as $modality => $capture) {
                try {
                    $probes[$modality] = $modality === 'fingerprint'
                        ? $this->client->fingerprintTemplate($capture->image())
                        : $this->client->irisTemplate($capture->image(), $capture->position);
                } catch (PoorCapture) {
                    $poor[] = $modality;
                }
            }
            if ($poor) {
                return $this->record($check, $operator, IdentityOutcome::Retry,
                    'Poor quality: capture the '.implode(' and the ', $poor).' again. This did not use an attempt.', 'poor_quality', ['poor' => $poor]);
            }
            $passed = IdentityDecision::passes(
                $this->client->fingerprintScore($probes['fingerprint'], $stored['fingerprint:'.$finger->position]['template']),
                $this->client->irisDistance($probes['iris'], $stored['iris:'.$eye->position]['template']),
            );
        } catch (BiometricUnavailable $e) {
            return $notChecked($e->getMessage().' Nothing was compared against an attempt.', 'service_unavailable');
        }

        $attempts = $check->attempts + ($passed ? 0 : 1);
        $locked = ! $passed && $attempts >= config('academiq.biometric.max_attempts');
        $status = $passed ? 'confirmed' : ($locked ? 'locked' : 'pending');
        $simulated = $enrolment->simulated || $captures['fingerprint']->simulated || $captures['iris']->simulated;
        $outcome = $passed ? IdentityOutcome::Match : IdentityOutcome::NoMatch;

        $saved = IdentityCheck::where('check_id', $check->check_id)->where('status', 'pending')->where('claim', $claim)->update([
            'status' => $status, 'attempts' => $attempts, 'simulated' => $simulated,
            'decided_at' => $status === 'pending' ? null : now(),
        ]);
        if ($saved !== 1) {
            return $notChecked('This request changed while the attempt was running. Open it again.', 'conflict');
        }
        $this->addHistory($check, $operator, $outcome);
        $check->refresh();
        AuditLogger::log('biometric.attempt', 'identity_check', $check->check_id,
            ['outcome' => $outcome->value, 'attempts_used' => $attempts, 'simulated' => $simulated], $operator);
        if ($status !== 'pending') {
            $this->announce($check, $operator);
        }

        return new AttemptResult($outcome, match (true) {
            $passed => 'Identity confirmed: fingerprint and iris both matched.',
            $locked => 'Not matched. The request is now locked and goes to KUET staff review.',
            default => 'Not matched. Attempts left: '.$check->attemptsLeft().'.',
        });
    }

    public function review(IdentityCheck $check, User $staff, string $action, string $note): void
    {
        $unlock = $action === 'unlock';
        $change = $unlock
            ? ['status' => 'pending', 'attempts' => 0, 'decided_at' => null]
            : ['status' => 'not_confirmed', 'decided_at' => now()];
        $reviews = array_merge($check->reviews ?? [], [['at' => now()->toIso8601String(), 'staff_id' => (string) $staff->getKey(), 'action' => $unlock ? 'unlock' : 'close', 'note' => $note]]);
        if (IdentityCheck::where('check_id', $check->check_id)->where('status', 'locked')->update($change + ['reviews' => $reviews]) !== 1) {
            throw ValidationException::withMessages(['review' => 'This request is not waiting for review.']);
        }
        AuditLogger::log($unlock ? 'biometric.review_unlocked' : 'biometric.review_closed', 'identity_check', $check->check_id, [], $staff);
        if ($unlock) {
            Notifier::send($check->student_id, 'biometric.check_unlocked', 'Identity check reopened',
                'KUET staff reopened your identity check. Please visit the identity desk again.', route('student.biometrics.index'));
        } else {
            $this->notifyResult($check->refresh());
        }
    }

    private function announce(IdentityCheck $check, User $operator): void
    {
        if ($check->status === 'locked') {
            AuditLogger::log('biometric.check_locked', 'identity_check', $check->check_id, ['attempts_used' => $check->attempts], $operator);
            foreach (User::where('role', 'admin')->where('is_active', true)->get() as $admin) {
                Notifier::send((string) $admin->getKey(), 'biometric.review_needed', 'Identity check needs review',
                    "Request {$check->check_id} locked after failed attempts.", route('admin.identity'));
            }
        }
        $this->notifyResult($check);
    }

    private function notifyResult(IdentityCheck $check): void
    {
        $result = $check->forEmployer()['result'];
        Notifier::send($check->employer_id, 'biometric.check_result', 'Identity check result',
            "Request {$check->check_id}: $result.", route('employer.identity.show', $check->check_id));
        Notifier::send($check->student_id, 'biometric.check_result', 'Identity check result',
            "Your identity check for {$check->company_name}: $result.", route('student.biometrics.index'));
    }

    private function record(IdentityCheck $check, User $operator, IdentityOutcome $outcome, string $message, string $reason, array $meta = []): AttemptResult
    {
        AuditLogger::log('biometric.attempt', 'identity_check', $check->check_id,
            ['outcome' => $outcome->value, 'reason' => $reason] + $meta, $operator);
        $this->addHistory($check, $operator, $outcome);

        return new AttemptResult($outcome, $message);
    }

    private function addHistory(IdentityCheck $check, User $operator, IdentityOutcome $outcome): void
    {
        IdentityCheck::where('check_id', $check->check_id)->push('history',
            ['at' => now()->toIso8601String(), 'operator_id' => (string) $operator->getKey(), 'outcome' => $outcome->value]);
    }
}
