<?php

namespace App\Enums;

enum Modality: string
{
    case Fingerprint = 'fingerprint';
    case Iris = 'iris';

    public function positions(): array
    {
        return match ($this) {
            self::Fingerprint => [
                'right_thumb', 'right_index', 'right_middle', 'right_ring', 'right_little',
                'left_thumb', 'left_index', 'left_middle', 'left_ring', 'left_little',
            ],
            self::Iris => ['left', 'right'],
        };
    }
}
