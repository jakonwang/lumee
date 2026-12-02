<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A till (收银机) at a shop location. Sales rung up here take stock from that location. */
class PosRegister extends Model
{
    use BelongsToStore;

    public const MAX = 50;

    protected $fillable = ['location_id', 'name', 'receipt_header', 'receipt_footer', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'location_id' => 'integer'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(PosShift::class, 'register_id');
    }

    public function openShift(): ?PosShift
    {
        return $this->shifts()->whereNull('closed_at')->latest('id')->first();
    }
}
