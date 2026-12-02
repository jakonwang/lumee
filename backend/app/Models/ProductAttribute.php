<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One spec of the store's attribute library (规格参数): name, group, unit and type. With a product line it is that
 * line's spec template (pre-listed in the product editor); without, it applies to every product. Filterable
 * attributes become collection filters, comparable ones rows on /compare. See App\Catalog\ProductSpecs.
 */
class ProductAttribute extends Model
{
    use BelongsToStore, \App\I18n\HasTranslations;

    public const TRANSLATION_TYPE = 'attribute';

    public const TRANSLATABLE = ['name', 'group'];

    public const TYPES = ['text' => '文字', 'number' => '数字', 'bool' => '是 / 否', 'select' => '选项'];

    public const MAX_OPTIONS = 50;

    protected $fillable = ['product_line_id', 'name', 'group', 'unit', 'type', 'options', 'filterable', 'comparable', 'position'];

    protected function casts(): array
    {
        return ['options' => 'array', 'filterable' => 'boolean', 'comparable' => 'boolean', 'position' => 'integer'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(ProductLine::class, 'product_line_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class, 'attribute_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'product_line_id' => $this->product_line_id,
            'name' => $this->getRawOriginal('name') ?? $this->name, 'group' => $this->getRawOriginal('group') ?? $this->group,
            'unit' => $this->unit, 'type' => $this->type, 'options' => array_values((array) $this->options),
            'filterable' => (bool) $this->filterable, 'comparable' => (bool) $this->comparable, 'position' => (int) $this->position,
        ];
    }
}
