<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'task_id', 'user_id', 'operation', 'status', 'request_payload', 'result_payload',
    'error_code', 'error_message', 'phase', 'attempts', 'claimed_at', 'lease_expires_at', 'completed_at',
])]
class MovieSourceTask extends Model
{
    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'result_payload' => 'array',
            'attempts' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
