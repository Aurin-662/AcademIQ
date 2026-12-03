<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class VerificationBatchItem extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'verification_batch_items';
    protected $guarded = [];
    protected $casts = ['claimed_at' => 'datetime'];
}
