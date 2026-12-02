<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'plan', 'preorder', 'gift',
        'store_id', 'product_id', 'variant_id', 'title', 'variant_title',
        'sku', 'image', 'price', 'unit_cost', 'quantity', 'refunded_quantity', 'total',
    ];

    protected static function booted(): void
    {
        // Profit ledger: the variant's cost at the time of the sale (store currency), whichever way the order was made
        static::creating(function (OrderItem $item) {
            if ($item->unit_cost === null && $item->variant_id) {
                $item->unit_cost = ProductVariant::withoutGlobalScopes()->whereKey($item->variant_id)->value('cost');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'preorder' => 'boolean', 'gift' => 'array','price' => 'integer', 'unit_cost' => 'integer', 'quantity' => 'integer', 'refunded_quantity' => 'integer', 'total' => 'integer'];
    }

    public function refundableQuantity(): int
    {
        return max(0, $this->quantity - $this->refunded_quantity);
    }
}
