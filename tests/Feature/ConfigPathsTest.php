<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ConfigPathsTest extends TestCase
{
    private function configWith(string $name, string $value): array
    {
        $saved = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        $_ENV[$name] = $_SERVER[$name] = $value;
        try {
            return require config_path('academiq.php');
        } finally {
            [$env, $server] = $saved;
            if ($env === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
        }
    }

    public static function paths(): array
    {
        return [
            'issuer keys' => ['ISSUER_KEY_PATH', 'issuer_key_path', 'app/issuer-keys'],
            'simulation data' => ['BIOMETRIC_SIMULATION_PATH', 'biometric.simulation_path', 'simulation'],
        ];
    }

    #[DataProvider('paths')]
    public function test_empty_and_relative_paths_resolve_from_the_project_not_the_working_directory(string $env, string $key, string $default): void
    {
        $value = fn (string $given) => data_get($this->configWith($env, $given), $key);

        $this->assertSame(storage_path($default), $value(''));
        $this->assertSame(base_path('storage/app/custom'), $value('storage/app/custom'));
        $this->assertSame('/var/lib/academiq/keys', $value('/var/lib/academiq/keys'));
        $this->assertSame('C:\\secrets\\keys', $value('C:\\secrets\\keys'));
    }
}
