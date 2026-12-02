<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A paid order's goods bought from the supplier (代发采购), see App\Orders\Dropship. */
class SupplierOrder extends Model
{
    use BelongsToStore;

    protected $fillable = ['order_id', 'supplier_ref', 'cost', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['order_id' => 'integer', 'cost' => 'integer', 'user_id' => 'integer'];
    }
}
