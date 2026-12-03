<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class StudentReference extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'student_references';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['self_registered' => 'boolean', 'confirmed_at' => 'datetime'];
    }

    public function isUnconfirmed(): bool
    {
        return (bool) $this->self_registered && $this->confirmed_at === null;
    }
}
