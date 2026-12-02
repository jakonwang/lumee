<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * One message in a conversation with the AI store manager (a run of kind 'chat'). role: user | assistant | tool;
 * content: normalized blocks — text {text} | tool_use {name, input, action_id, status} | tool_result {name, status, summary}.
 */
class OperatorMessage extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    protected $fillable = ['run_id', 'user_id', 'role', 'content'];

    protected function casts(): array
    {
        return ['content' => 'array'];
    }

    /** The plain text of the message */
    public function text(): string
    {
        return trim(implode("\n\n", array_column(array_filter((array) $this->content, fn ($b) => ($b['type'] ?? '') === 'text'), 'text')));
    }
}
