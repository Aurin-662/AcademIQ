<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class IdentityCheck extends Model
{
    public const METHOD = 'fingerprint+iris';

    protected $connection = 'mongodb';

    protected $table = 'identity_checks';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'claimed_until' => 'datetime', 'simulated' => 'boolean', 'attempts' => 'integer'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['pending', 'locked'], true);
    }

    public function attemptsLeft(): int
    {
        return max(0, config('academiq.biometric.max_attempts') - $this->attempts);
    }

    public function forEmployer(): array
    {
        $decided = $this->status !== 'pending';

        return [
            'check_id' => $this->check_id,
            'token_id' => $this->token_id,
            'requested_at' => $this->created_at,
            'result' => match (true) {
                ! $decided => 'Not checked yet',
                $this->status === 'confirmed' => 'Identity confirmed',
                default => 'Identity not confirmed',
            },
            'confirmed' => $decided ? $this->status === 'confirmed' : null,
            'method' => self::METHOD,
            'time' => $decided ? $this->decided_at : null,
            'simulated' => $decided ? (bool) $this->simulated : null,
        ];
    }
}
