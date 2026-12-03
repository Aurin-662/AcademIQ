<?php

$directory = function (string $name, string $default): string {
    $path = (string) env($name);
    if ($path === '') {
        return $default;
    }

    $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:/', $path);

    return $absolute ? $path : base_path($path);
};

return [
    'programmes' => [
        1 => 'Computer Science & Engineering', 2 => 'Electrical & Electronic Engineering', 3 => 'Mechanical Engineering',
        4 => 'Civil Engineering', 5 => 'Industrial Engineering & Management', 6 => 'Electronics & Communication Engineering',
        7 => 'Urban & Regional Planning', 8 => 'Building Engineering & Construction Management', 9 => 'Architecture',
        10 => 'Biomedical Engineering', 11 => 'Materials Science & Engineering',
    ],
    'department_codes' => [1 => 'CSE', 2 => 'EEE', 3 => 'ME', 4 => 'CE', 5 => 'IEM', 6 => 'ECE', 7 => 'URP', 8 => 'BECM', 9 => 'ARCH', 10 => 'BME', 11 => 'MSE'],

    'password_min' => 6,
    'student_email_domain' => 'stud.kuet.ac.bd',
    'student_roll_digits' => 7,
    'degrees' => [1 => 'Bachelor of Science (BSc)', 2 => 'Master of Science (MSc)', 3 => 'Doctor of Philosophy (PhD)'],

    'institutions' => [1 => 'Khulna University of Engineering & Technology (KUET)'],
    'aliases' => [
        'programmes' => [1 => ['cse', 'cs'], 2 => ['eee'], 3 => ['me'], 4 => ['ce'], 5 => ['iem', 'ipe', 'industrial & production engineering'], 6 => ['ece'],
            7 => ['urp'], 8 => ['becm'], 9 => ['arch'], 10 => ['bme'], 11 => ['mse']],
        'degrees' => [1 => ['bsc', 'bachelor'], 2 => ['msc', 'master'], 3 => ['phd', 'doctorate']],
        'institutions' => [1 => ['kuet']],
    ],
    'import_max_rows' => (int) env('IMPORT_MAX_ROWS', 500),
    'min_passing_year' => 1986,
    'bulk_max_tokens' => (int) env('BULK_MAX_TOKENS', 500),

    'issuer_key_path' => $directory('ISSUER_KEY_PATH', storage_path('app/issuer-keys')),
    'node_bin' => env('NODE_BIN', 'node'),
    'credential_schema' => 'academiq.credential.v1',

    'biometric' => [
        'capture_mode' => env('BIOMETRIC_CAPTURE_MODE', 'simulation'),
        'simulation_path' => $directory('BIOMETRIC_SIMULATION_PATH', storage_path('simulation')),
        'max_image_bytes' => 8 * 1024 * 1024,

        'service_url' => env('BIOMETRIC_SERVICE_URL', 'http://biometric-service:8080'),
        'service_secret' => env('BIOMETRIC_SHARED_SECRET'),
        'service_timeout' => 30,

        'key' => env('BIOMETRIC_KEY'),

        'min_fingerprint_quality' => 50,
        'min_fingers' => 2,

        'match' => ['fingerprint_min_score' => 40.0, 'iris_max_distance' => 0.35],
        'max_attempts' => 3,

        'retention_days' => (int) env('BIOMETRIC_RETENTION_DAYS', 1825),
    ],
];
