<?php

namespace App\Services\Biometrics;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use SensitiveParameter;

class TemplateVault
{
    private const CIPHER = 'aes-256-gcm';

    public function seal(string $studentId, #[SensitiveParameter] array $templates): string
    {
        return $this->encrypter()->encryptString(json_encode(
            ['student_id' => $studentId, 'templates' => $templates],
            JSON_THROW_ON_ERROR,
        ));
    }

    public function open(string $studentId, #[SensitiveParameter] string $payload): array
    {
        try {
            $data = json_decode($this->encrypter()->decryptString($payload), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException) {
            throw new BiometricUnavailable('Stored templates cannot be decrypted. Check BIOMETRIC_KEY.');
        }
        if (! hash_equals((string) ($data['student_id'] ?? ''), $studentId)) {
            throw new BiometricUnavailable('Stored templates do not belong to this student.');
        }

        return $data['templates'];
    }

    public function assertConfigured(): void
    {
        $this->encrypter();
    }

    private function encrypter(): Encrypter
    {
        $key = $this->bytes((string) config('academiq.biometric.key'));
        if (strlen($key) !== 32) {
            throw new BiometricUnavailable('BIOMETRIC_KEY must be set to a 32-byte key ("base64:...").');
        }
        if (hash_equals($this->bytes((string) config('app.key')), $key)) {
            throw new BiometricUnavailable('BIOMETRIC_KEY must be different from APP_KEY.');
        }

        return new Encrypter($key, self::CIPHER);
    }

    private function bytes(#[SensitiveParameter] string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key;
    }
}
