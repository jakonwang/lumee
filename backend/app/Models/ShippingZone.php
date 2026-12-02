<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingZone extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'name', 'countries', 'position'];

    protected function casts(): array
    {
        return ['countries' => 'array'];
    }

    /** The current store's zones with their rates, loaded once per request (product pages read them twice) */
    public static function forRequest(): \Illuminate\Support\Collection
    {
        $key = 'lumee_zones_'.app(\App\Tenancy\CurrentStore::class)->get()?->id;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, self::with('rates')->orderBy('position')->get());
        }

        return request()->attributes->get($key);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class, 'zone_id')->orderBy('position');
    }

    public function isRestOfWorld(): bool
    {
        return empty($this->countries);
    }
}
