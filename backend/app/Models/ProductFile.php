<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * A file of a product, kept on the private disk: paid digital delivery (public = false, sent after payment), or a public
 * spec sheet / manual / certificate anyone can download from the product page (public = true, label shown to shoppers).
 */
class ProductFile extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'product_id', 'path', 'filename', 'size', 'public', 'label'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'public' => 'boolean'];
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'filename' => $this->filename, 'size' => $this->size, 'public' => (bool) $this->public, 'label' => $this->label, 'created_at' => $this->created_at];
    }

    protected static function booted(): void
    {
        static::deleted(fn (ProductFile $f) => Storage::disk('local')->delete($f->path));
    }
}
