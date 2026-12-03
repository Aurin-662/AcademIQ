<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class BiometricEnrolment extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'biometric_templates';

    protected $guarded = [];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['consent_at' => 'datetime', 'enrolled_at' => 'datetime',
            'expires_at' => 'datetime', 'simulated' => 'boolean'];
    }

    public static function idFor(string $studentId): string
    {
        return 'bio-'.$studentId;
    }

    public static function forStudent(string $studentId): ?self
    {
        return static::where('student_id', $studentId)->first();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
