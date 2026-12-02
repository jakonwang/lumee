<?php

namespace App\Models;

use App\Support\Money;
use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductVariant extends Model
{
    use BelongsToStore;

    /** Stock set through the editor, CSV import or API saves is logged (atomic changes use Services\Inventory). */
    protected static function booted(): void
    {
        static::saved(function (ProductVariant $v) {
            if ($v->wasRecentlyCreated || $v->wasChanged('price')) {
                \App\Catalog\PriceHistory::record($v);   // EU "lowest price of the last 30 days"
            }
            $qty = (int) $v->inventory_quantity;
            if ($v->wasRecentlyCreated) {
                $loc = \App\Services\Inventory::absorbDirectChange($v, 0, $qty, true);   // stock starts at the default location
                $qty !== 0 && \App\Services\Inventory::log($v, $qty, \App\Services\Inventory::currentReason() === 'edit' ? 'created' : \App\Services\Inventory::currentReason(), null, null, $loc);
            } elseif ($v->wasChanged('inventory_quantity')) {
                $before = (int) $v->getOriginal('inventory_quantity');
                $loc = \App\Services\Inventory::absorbDirectChange($v, $before, $qty, false);
                \App\Services\Inventory::log($v, $qty - $before, \App\Services\Inventory::currentReason(), null, null, $loc);
                rescue(fn () => app(\App\Marketing\StockAlerts::class)->restocked($v->id, $before, $qty));   // back-in-stock emails
            }
        });
    }

    protected $fillable = [
        'product_id', 'image_id', 'title', 'sku', 'price', 'compare_at_price', 'cost',
        'inventory_quantity', 'weight', 'options', 'position', 'barcode',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'price' => 'integer',
            'compare_at_price' => 'integer',
            'cost' => 'integer',
            'inventory_quantity' => 'integer',
            'weight' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Stock per location (the total is inventory_quantity). */
    public function levels(): HasMany
    {
        return $this->hasMany(InventoryLevel::class, 'variant_id');
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(ProductImage::class, 'image_id');
    }

    /** Storefront in another language: option names/values (and the title built from them) translated. */
    public function getAttribute($key)
    {
        $value = parent::getAttribute($key);

        // Storefront: an active sale or the customer's wholesale price lowers the price (the lower wins);
        // the original becomes the crossed-out price
        if (($key === 'price' || $key === 'compare_at_price') && $this->exists) {
            $promos = app(\App\Promotions\Promotions::class);
            if ($promos->enabled()) {
                $raw = (int) parent::getAttribute('price');
                $compare = parent::getAttribute('compare_at_price');
                // Inside a market: the market's fixed price, else the store price converted (sales apply on top)
                $markets = app(\App\Markets\MarketContext::class);
                $storeId = parent::getAttribute('store_id');   // not always selected (e.g. "variants:id,price")
                if ($markets->activeFor($storeId === null ? null : (int) $storeId)) {
                    [$raw, $compare] = $markets->variantPrices((int) parent::getAttribute('id'), $raw, $compare === null ? null : (int) $compare);
                    $value = $key === 'price' ? $raw : $compare;
                }
                $sale = $promos->salePrice((int) parent::getAttribute('product_id'), $raw);
                $best = min($sale, app(\App\Pricing\PriceLists::class)->price((int) parent::getAttribute('id'), $raw));
                if ($best !== $raw) {
                    return $key === 'price' ? $best : max($raw, (int) $compare);
                }
            }

            return $value;
        }

        $l10n = app(\App\I18n\Localization::class);
        if (! $l10n->translating() || ! in_array($key, ['options', 'title'], true) || ! $this->exists) {
            return $value;
        }
        $options = (array) parent::getAttribute('options');
        if (! $options) {
            return $value;   // single-variant product ("Default")
        }
        $pid = (int) $this->product_id;
        $translated = [];
        foreach ($options as $name => $v) {
            $translated[$l10n->pick('product', $pid, "option.{$name}", $name)] = $l10n->pick('product', $pid, "option.{$name}.{$v}", $v);
        }

        return $key === 'options' ? $translated : implode(' / ', $translated);
    }

    public function formattedPrice(): string
    {
        return Money::format($this->price);
    }
}
