<?php

namespace App\Services\Biometrics\Capture;

interface CaptureSource
{
    public function simulated(): bool;

    public function capture(CaptureRequest $request): Capture;
}
