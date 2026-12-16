<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobRun extends Model
{
    protected $table = 'job_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'locked_until' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
