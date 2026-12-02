<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** The page a catalog product was collected from. */
class ProductSource extends Model
{
    use BelongsToStore;

    protected $fillable = ['product_id', 'url', 'url_hash', 'platform', 'currency'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    public function product(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
