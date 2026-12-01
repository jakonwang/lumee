<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** One thing the AI store manager did (or was stopped from doing). */
class OperatorAction extends Model
{
    use BelongsToStore;

    protected $fillable = ['run_id', 'tool', 'area', 'reason', 'input', 'result', 'status', 'subject_type', 'subject_id'];

    protected function casts(): array
    {
        return ['input' => 'array', 'result' => 'array'];
    }
}
