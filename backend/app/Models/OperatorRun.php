<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One run of the AI store manager (kind: hourly check | daily plan | weekly review | chat). See App\Operator\Operator. */
class OperatorRun extends Model
{
    use BelongsToStore;

    public const KINDS = ['hourly', 'daily', 'weekly', 'chat'];

    protected $fillable = ['trigger', 'kind', 'title', 'status', 'summary', 'plan', 'actions_count', 'turns', 'input_tokens', 'output_tokens', 'web_searches', 'cost_usd', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['plan' => 'array', 'cost_usd' => 'float', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function actions(): HasMany
    {
        return $this->hasMany(OperatorAction::class, 'run_id');
    }

    /** A chat's messages (kind 'chat') */
    public function messages(): HasMany
    {
        return $this->hasMany(OperatorMessage::class, 'run_id');
    }
}
