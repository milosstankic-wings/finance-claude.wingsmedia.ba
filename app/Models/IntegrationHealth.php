<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationHealth extends Model
{
    protected $table = 'integration_health';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_success_at' => 'datetime',
            'last_attempt_at' => 'datetime',
        ];
    }
}
