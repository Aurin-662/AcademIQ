<?php

namespace App\Services\Biometrics;

use SensitiveParameter;

class IdentityDecision
{
    public static function passes(#[SensitiveParameter] float $fingerprintScore, #[SensitiveParameter] float $irisDistance): bool
    {
        $fingerprint = self::fingerprintPasses($fingerprintScore);
        $iris = self::irisPasses($irisDistance);

        return $fingerprint && $iris;
    }

    public static function fingerprintPasses(#[SensitiveParameter] float $score): bool
    {
        return $score >= config('academiq.biometric.match.fingerprint_min_score');
    }

    public static function irisPasses(#[SensitiveParameter] float $distance): bool
    {
        return $distance <= config('academiq.biometric.match.iris_max_distance');
    }
}
