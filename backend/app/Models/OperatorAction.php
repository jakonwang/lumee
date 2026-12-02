<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing the AI store manager did, was stopped from doing, or asked the merchant to approve.
 * status: ok | error | blocked | pending (waiting for approval) | undone; approval: null (ran on its own) | pending | approved | rejected | expired.
 */
class OperatorAction extends Model
{
    use BelongsToStore;

    protected $fillable = ['run_id', 'tool', 'area', 'reason', 'input', 'result', 'status', 'approval', 'subject_type', 'subject_id', 'undo'];

    protected function casts(): array
    {
        return ['input' => 'array', 'result' => 'array', 'undo' => 'array', 'decided_at' => 'datetime', 'undone_at' => 'datetime'];
    }
}
