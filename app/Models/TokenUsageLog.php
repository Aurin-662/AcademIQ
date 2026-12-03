<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class TokenUsageLog extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'token_usage_logs';
    protected $guarded = [];
}
