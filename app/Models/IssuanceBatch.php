<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class IssuanceBatch extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'issuance_batches';
    protected $guarded = [];
}
