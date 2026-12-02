<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A to-do the AI store manager left for the merchant or shop staff (things it can't or may not do itself). */
class OperatorTask extends Model
{
    use BelongsToStore;

    /** offline = physical shops; line = a product line / brand */
    public const AREAS = ['offline', 'line', 'products', 'inventory', 'pricing', 'promotions', 'content', 'service', 'orders', 'ads', 'suppliers', 'other'];

    public const PRIORITIES = ['low', 'normal', 'high'];

    public const STATUSES = ['open', 'done', 'dismissed'];

    protected $fillable = ['run_id', 'area', 'title', 'body', 'priority', 'due_on', 'subject_type', 'subject_id', 'status'];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'subject_id' => 'integer', 'run_id' => 'integer'];
    }
}
