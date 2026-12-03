<?php

namespace App\Services\Biometrics\Capture;

use App\Enums\Modality;
use LogicException;
use SensitiveParameter;

final class CaptureRequest
{
    private function __construct(
        public readonly Modality $modality,
        public readonly string $position,
        public readonly ?string $personId = null,
        public readonly ?string $sample = null,
        #[SensitiveParameter] private readonly ?string $upload = null,
    ) {
        if (! in_array($position, $modality->positions(), true)) {
            throw new CaptureException('Unknown finger or eye for this capture.');
        }
    }

    public static function fromDataset(Modality $modality, string $position, string $personId, string $sample): self
    {
        return new self($modality, $position, personId: $personId, sample: $sample);
    }

    public static function fromUpload(Modality $modality, string $position, #[SensitiveParameter] string $bytes): self
    {
        return new self($modality, $position, upload: $bytes);
    }

    public static function fromScanner(Modality $modality, string $position): self
    {
        return new self($modality, $position);
    }

    public function upload(): ?string
    {
        return $this->upload;
    }

    public function __debugInfo(): array
    {
        return [
            'modality' => $this->modality->value,
            'position' => $this->position,
            'personId' => $this->personId,
            'sample' => $this->sample,
            'upload' => $this->upload === null ? null : '[redacted]',
        ];
    }

    public function __serialize(): array
    {
        throw new LogicException('Capture requests may carry an image and must not be serialised.');
    }
}
