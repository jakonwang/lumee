<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product's value of one spec (primary key product_id + attribute_id; value_num set for numbers). */
class ProductAttributeValue extends Model
{
    use BelongsToStore;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = ['product_id', 'attribute_id', 'value', 'value_num'];

    protected function casts(): array
    {
        return ['value_num' => 'float'];
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(ProductAttribute::class, 'attribute_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
