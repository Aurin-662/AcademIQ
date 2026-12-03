<?php

namespace App\Providers;

use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureSource;
use App\Services\Biometrics\Capture\HardwareBridgeSource;
use App\Services\Biometrics\Capture\SimulatedDatasetSource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SimulatedDatasetSource::class, fn () => new SimulatedDatasetSource(
            config('academiq.biometric.simulation_path'),
            config('academiq.biometric.max_image_bytes'),
        ));
        $this->app->bind(CaptureSource::class, fn ($app) => match (config('academiq.biometric.capture_mode')) {
            'simulation' => $app->make(SimulatedDatasetSource::class),
            'hardware' => $app->make(HardwareBridgeSource::class),
            default => throw new CaptureException('BIOMETRIC_CAPTURE_MODE must be "simulation" or "hardware".'),
        });
    }

    public function boot(): void
    {
    }
}
