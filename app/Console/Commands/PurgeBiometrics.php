<?php

namespace App\Console\Commands;

use App\Models\BiometricEnrolment;
use App\Services\Biometrics\EnrolmentService;
use App\Services\Notifier;
use Illuminate\Console\Command;

class PurgeBiometrics extends Command
{
    protected $signature = 'academiq:purge-biometrics';

    protected $description = 'Delete biometric templates whose retention period has ended.';

    public function handle(EnrolmentService $enrolments): int
    {
        $purged = 0;
        foreach (BiometricEnrolment::where('expires_at', '<', now())->get(['student_id']) as $expired) {
            if ($enrolments->delete($expired->student_id, 'biometric.purged')) {
                Notifier::send($expired->student_id, 'biometric.purged', 'Biometric templates deleted',
                    'The retention period ended, so your fingerprint and iris templates were deleted.', route('student.biometrics.index'));
                $purged++;
            }
        }
        $this->info("Deleted $purged expired enrolment(s).");

        return 0;
    }
}
