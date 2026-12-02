<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** What the AI store manager remembers between runs: the merchant's goals and KPIs, its own notes, lessons and decisions. */
class OperatorMemory extends Model
{
    use BelongsToStore;

    public const KINDS = ['goal', 'kpi', 'note', 'lesson', 'decision'];

    public const METRICS = ['revenue', 'orders', 'conversion', 'aov', 'roas', 'margin', 'profit'];

    protected $fillable = ['kind', 'title', 'body', 'data', 'source', 'pinned', 'expires_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'pinned' => 'boolean', 'expires_at' => 'datetime'];
    }

    /** Not expired */
    public function scopeCurrent($q)
    {
        return $q->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
