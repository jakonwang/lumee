<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A product search for the browser extension to run (App\Collect\Sourcing). */
class SourcingTask extends Model
{
    use BelongsToStore;

    public const STATUSES = ['queued', 'running', 'done', 'failed', 'cancelled'];

    protected $fillable = ['run_id', 'site', 'keyword', 'max_items', 'note', 'status', 'found', 'collected', 'error', 'claimed_at', 'finished_at'];

    protected function casts(): array
    {
        return ['max_items' => 'integer', 'found' => 'integer', 'collected' => 'integer', 'run_id' => 'integer',
            'claimed_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
