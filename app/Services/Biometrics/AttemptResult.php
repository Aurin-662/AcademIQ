<?php

namespace App\Services\Biometrics;

use App\Enums\IdentityOutcome;

final class AttemptResult
{
    public function __construct(public readonly IdentityOutcome $outcome, public readonly string $message) {}
}
