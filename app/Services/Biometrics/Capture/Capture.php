<?php

namespace App\Services\Biometrics\Capture;

use App\Enums\Modality;
use LogicException;
use SensitiveParameter;

final class Capture
{
    public function __construct(
        public readonly Modality $modality,
        public readonly string $position,
        #[SensitiveParameter] private readonly string $image,
        public readonly bool $simulated,
        public readonly string $origin,
    ) {}

    public function image(): string
    {
        return $this->image;
    }

    public function __debugInfo(): array
    {
        return [
            'modality' => $this->modality->value,
            'position' => $this->position,
            'image' => '[redacted]',
            'simulated' => $this->simulated,
            'origin' => $this->origin,
        ];
    }

    public function __serialize(): array
    {
        throw new LogicException('Captured images must not be serialised.');
    }
}
