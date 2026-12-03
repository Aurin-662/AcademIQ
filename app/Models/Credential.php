<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Credential extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'credentials';
    protected $guarded = [];

    protected $casts = ['reissue_requested_at' => 'datetime'];

    public function needsReissue(): bool
    {
        return $this->credential_status === 'active' && $this->reissue_requested_at !== null;
    }
}
