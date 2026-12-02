<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Goods moving between two locations (库存调拨): draft → in_transit → received (or cancelled). See App\Inventory\Transfers. */
class StockTransfer extends Model
{
    use BelongsToStore;

    public const STATUSES = ['draft', 'in_transit', 'received', 'cancelled'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['items' => 'array', 'number' => 'integer', 'shipped_at' => 'datetime', 'received_at' => 'datetime'];
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    public function name(): string
    {
        return 'T'.$this->number;
    }

    public function units(): int
    {
        return (int) collect($this->items)->sum('quantity');
    }
}
