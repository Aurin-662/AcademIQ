<?php

namespace App\Services\Biometrics;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

class BiometricClient
{
    public function fingerprintTemplate(#[SensitiveParameter] string $image): string
    {
        $response = $this->post('/fp/template', $image);
        $template = $response->json('template');
        $quality = $response->json('quality');
        if (! is_string($template) || $template === '' || ! is_int($quality)) {
            throw new BiometricUnavailable('The matching service sent an unexpected answer.');
        }
        if ($quality < config('academiq.biometric.min_fingerprint_quality')) {
            throw new PoorCapture('Poor image quality.');
        }

        return $template;
    }

    public function irisTemplate(#[SensitiveParameter] string $image, string $eye): array
    {
        $template = $this->post('/iris/template?eye='.($eye === 'right' ? 'right' : 'left'), $image)->json('template');
        if (! is_array($template) || ! isset($template['iris_codes'], $template['mask_codes'])) {
            throw new BiometricUnavailable('The matching service sent an unexpected answer.');
        }

        return $template;
    }

    public function fingerprintScore(#[SensitiveParameter] string $probe, #[SensitiveParameter] string $candidate): float
    {
        return $this->compare('/fp/compare', $probe, $candidate, 'score');
    }

    public function irisDistance(#[SensitiveParameter] array $probe, #[SensitiveParameter] array $candidate): float
    {
        return $this->compare('/iris/compare', $probe, $candidate, 'distance');
    }

    private function compare(string $path, #[SensitiveParameter] mixed $probe, #[SensitiveParameter] mixed $candidate, string $field): float
    {
        $response = $this->send(fn (PendingRequest $http) => $http->asJson()->post($path, ['probe' => $probe, 'candidate' => $candidate]));
        $value = $response->successful() ? $response->json($field) : null;
        if (! (is_int($value) || is_float($value)) || $value < 0) {
            throw new BiometricUnavailable('The matching service is unavailable.');
        }

        return (float) $value;
    }

    private function send(callable $call): Response
    {
        $secret = (string) config('academiq.biometric.service_secret');
        if ($secret === '') {
            throw new BiometricUnavailable('BIOMETRIC_SHARED_SECRET is not configured.');
        }
        try {
            return $call(Http::baseUrl(config('academiq.biometric.service_url'))
                ->withHeaders(['X-Biometric-Secret' => $secret])
                ->connectTimeout(5)
                ->timeout(config('academiq.biometric.service_timeout')));
        } catch (Throwable) {
            throw new BiometricUnavailable('The matching service could not be reached.');
        }
    }

    private function post(string $path, #[SensitiveParameter] string $image): Response
    {
        $response = $this->send(fn (PendingRequest $http) => $http->withBody($image, 'application/octet-stream')->post($path));
        if (in_array($response->status(), [400, 413, 422], true)) {
            throw new PoorCapture('The image could not be used.');
        }
        if (! $response->successful()) {
            throw new BiometricUnavailable('The matching service is unavailable.');
        }

        return $response;
    }
}
