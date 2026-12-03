<?php

namespace App\Services\Biometrics\Capture;

final class HardwareBridgeSource implements CaptureSource
{
    public function simulated(): bool
    {
        return false;
    }

    public function capture(CaptureRequest $request): Capture
    {
        throw new CaptureException(
            'Hardware capture is not implemented: this build has no scanner bridge. '
            .'Set BIOMETRIC_CAPTURE_MODE=simulation to use dataset images.'
        );
    }
}
