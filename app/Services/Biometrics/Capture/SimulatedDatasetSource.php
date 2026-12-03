<?php

namespace App\Services\Biometrics\Capture;

use App\Enums\Modality;
use SensitiveParameter;

final class SimulatedDatasetSource implements CaptureSource
{
    private const PERSON_ID = '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    private const FILE_NAME = '/\A([a-z_]+?)__([A-Za-z0-9][A-Za-z0-9-]{0,63})\.(png|jpe?g|bmp|tiff?)\z/i';

    private const IMAGE_TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_BMP, IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM];

    public function __construct(private readonly string $root, private readonly int $maxBytes) {}

    public function simulated(): bool
    {
        return true;
    }

    public function persons(Modality $modality): array
    {
        $base = $this->root.DIRECTORY_SEPARATOR.$modality->value;
        if (! is_dir($base)) {
            return [];
        }
        $persons = array_values(array_filter(
            scandir($base),
            fn (string $name) => $this->captures($modality, $name) !== [],
        ));
        natsort($persons);

        return array_values($persons);
    }

    public function captures(Modality $modality, string $personId): array
    {
        return array_map(
            fn (array $f) => ['position' => $f['position'], 'sample' => $f['sample'], 'poor' => str_starts_with($f['sample'], 'poor')],
            array_values($this->files($modality, $personId)),
        );
    }

    public function capture(CaptureRequest $request): Capture
    {
        $upload = $request->upload();
        if ($upload !== null) {
            return $this->accept($request, $upload, 'upload');
        }
        if ($request->personId === null || $request->sample === null) {
            throw new CaptureException('Choose a person and an image from the simulation dataset, or upload an image.');
        }
        $file = $this->files($request->modality, $request->personId)[$request->position.'/'.$request->sample] ?? null;
        if ($file === null) {
            throw new CaptureException('That image is not in the simulation dataset.');
        }
        if (filesize($file['path']) > $this->maxBytes) {
            throw new CaptureException('The image is too large.');
        }

        return $this->accept($request, (string) file_get_contents($file['path']), 'dataset');
    }

    private function files(Modality $modality, string $personId): array
    {
        if (! preg_match(self::PERSON_ID, $personId)) {
            return [];
        }
        $dir = $this->contained($this->root.DIRECTORY_SEPARATOR.$modality->value.DIRECTORY_SEPARATOR.$personId);
        if ($dir === null || ! is_dir($dir)) {
            return [];
        }

        $files = [];
        foreach (scandir($dir) as $name) {
            if (! preg_match(self::FILE_NAME, $name, $m) || ! in_array($m[1], $modality->positions(), true)) {
                continue;
            }
            $path = $this->contained($dir.DIRECTORY_SEPARATOR.$name);
            if ($path !== null && is_file($path)) {
                $files[$m[1].'/'.$m[2]] = ['position' => $m[1], 'sample' => $m[2], 'path' => $path];
            }
        }
        ksort($files, SORT_NATURAL);

        return $files;
    }

    private function contained(string $path): ?string
    {
        $root = realpath($this->root);
        $real = realpath($path);

        return $root !== false && $real !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR) ? $real : null;
    }

    private function accept(CaptureRequest $request, #[SensitiveParameter] string $bytes, string $origin): Capture
    {
        if (strlen($bytes) > $this->maxBytes) {
            throw new CaptureException('The image is too large.');
        }
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], self::IMAGE_TYPES, true)) {
            throw new CaptureException('The file is not a supported image (PNG, JPEG, BMP or TIFF).');
        }

        return new Capture($request->modality, $request->position, $bytes, simulated: true, origin: $origin);
    }
}
