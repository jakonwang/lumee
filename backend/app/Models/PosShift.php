<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cash shift (班次) on a register: opened with a float, closed with the counted drawer.
 * expected_cash = opening + cash sales − cash refunds; difference = counted − expected (over/short).
 */
class PosShift extends Model
{
    use BelongsToStore;

    protected $fillable = ['register_id', 'user_id', 'opened_at', 'closed_at', 'opening_cash', 'expected_cash', 'counted_cash', 'difference', 'note', 'totals'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime', 'closed_at' => 'datetime', 'totals' => 'array',
            'opening_cash' => 'integer', 'expected_cash' => 'integer', 'counted_cash' => 'integer', 'difference' => 'integer',
            'register_id' => 'integer', 'user_id' => 'integer',
        ];
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
