<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class VerificationBatch extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'verification_batches';
    protected $guarded = [];
    protected $casts = ['finished_at' => 'datetime'];
}
