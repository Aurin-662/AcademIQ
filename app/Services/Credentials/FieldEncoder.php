<?php

namespace App\Services\Credentials;

class FieldEncoder
{
    public static function fromString(string $s): string
    {
        return gmp_strval(gmp_import(substr(hash('sha256', $s, true), 0, 31)));
    }

    public static function randomSalt(): string
    {
        return gmp_strval(gmp_import(random_bytes(31)));
    }

    public static function cgpaX100(string $cgpa): int
    {
        return (int) round(((float) $cgpa) * 100);
    }

    public static function date(string $ymd): int
    {
        return (int) str_replace('-', '', $ymd);
    }

    public static function fields(string $credentialId, string $studentRef, int $cgpa, int $programme, int $degree, int $date, int $version, string $salt): array
    {
        return [self::fromString($credentialId), self::fromString($studentRef), (string) $cgpa, (string) $programme, (string) $degree, (string) $date, (string) $version, $salt];
    }
}
