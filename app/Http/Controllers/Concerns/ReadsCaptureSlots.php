<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\Modality;
use App\Services\Biometrics\Capture\CaptureException;
use App\Services\Biometrics\Capture\CaptureRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait ReadsCaptureSlots
{
    protected function captureRules(): array
    {
        return [
            'fp_person' => ['nullable', 'string', 'max:64'],
            'iris_person' => ['nullable', 'string', 'max:64'],
            'slots' => ['nullable', 'array'],
            'slots.*.position' => ['nullable', 'string', 'max:20'],
            'slots.*.sample' => ['nullable', 'string', 'max:100'],
            'slots.*.upload' => ['nullable', 'file', 'max:'.intdiv(config('academiq.biometric.max_image_bytes'), 1024)],
        ];
    }

    protected function captureRequests(Request $request, array $slots, array $data): array
    {
        $requests = $errors = [];
        foreach ($slots as $slot => $spec) {
            try {
                $requests[$slot] = $this->captureRequest($request, $slot, $spec, $data);
            } catch (CaptureException $e) {
                $errors["slots.$slot"] = $e->getMessage();
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $requests;
    }

    private function captureRequest(Request $request, string $slot, array $spec, array $data): CaptureRequest
    {
        $modality = $spec['modality'];
        $chosenPosition = $spec['position'] ?? (string) ($data['slots'][$slot]['position'] ?? '');
        $upload = $request->file("slots.$slot.upload");
        if ($upload) {
            return CaptureRequest::fromUpload($modality, $chosenPosition, (string) $upload->get());
        }
        if (config('academiq.biometric.capture_mode') !== 'simulation') {
            return CaptureRequest::fromScanner($modality, $chosenPosition);
        }

        $choice = explode('|', (string) ($data['slots'][$slot]['sample'] ?? ''), 2);
        $person = (string) ($data[$modality === Modality::Iris ? 'iris_person' : 'fp_person'] ?? '');
        if (count($choice) !== 2 || $person === '') {
            throw new CaptureException('Choose an image from the dataset, or upload one.');
        }
        if ($spec['position'] !== null && $choice[0] !== $spec['position']) {
            throw new CaptureException('That image is for the other eye.');
        }

        return CaptureRequest::fromDataset($modality, $choice[0], $person, $choice[1]);
    }
}
