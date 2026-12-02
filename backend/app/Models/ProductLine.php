<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A brand, product line or series (产品线 / 品牌 / 系列): its own branded catalog at /lines/{handle}.
 * Brands can hold series (parent_id, one level deep in the admin UI). See App\Catalog\ProductLines.
 */
class ProductLine extends Model
{
    use BelongsToStore, \App\I18n\HasTranslations;

    public const TRANSLATION_TYPE = 'line';

    public const TRANSLATABLE = ['title', 'tagline', 'story', 'seo'];

    public const KINDS = ['brand' => '品牌', 'line' => '产品线', 'series' => '系列'];

    public const MAX_HIGHLIGHTS = 4;

    protected $fillable = ['parent_id', 'kind', 'title', 'handle', 'tagline', 'story', 'hero_image_id', 'logo_id', 'accent', 'highlights', 'position', 'published', 'seo'];

    protected function casts(): array
    {
        return ['published' => 'boolean', 'highlights' => 'array', 'seo' => 'array', 'position' => 'integer'];
    }

    protected static function booted(): void
    {
        $bust = fn (self $l) => app(\App\Catalog\ProductLines::class)->forget((int) $l->store_id);
        static::saved($bust);
        static::deleted($bust);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position')->orderBy('id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function heroImage(): BelongsTo
    {
        return $this->belongsTo(StoreMedia::class, 'hero_image_id');
    }

    public function logo(): BelongsTo
    {
        return $this->belongsTo(StoreMedia::class, 'logo_id');
    }

    public function scopePublished(Builder $q): Builder
    {
        return $q->where('published', true);
    }

    /** Highlights in the shopper's language ("highlight.{i}.title" / ".text" translations). @return list<array{title:string,text:string}> */
    public function localizedHighlights(): array
    {
        $rows = array_values(array_filter((array) $this->highlights, fn ($h) => is_array($h) && trim((string) ($h['title'] ?? '')) !== ''));
        $l10n = app(\App\I18n\Localization::class);
        if ($this->exists && $l10n->translating()) {
            foreach ($rows as $i => $h) {
                foreach (['title', 'text'] as $f) {
                    $rows[$i][$f] = $l10n->get(self::TRANSLATION_TYPE, $this->id, "highlight.$i.$f") ?? ($h[$f] ?? '');
                }
            }
        }

        return array_map(fn ($h) => ['title' => (string) ($h['title'] ?? ''), 'text' => (string) ($h['text'] ?? '')], array_slice($rows, 0, self::MAX_HIGHLIGHTS));
    }

    /** Hero picture: the line's own, else its first product's. */
    public function heroUrl(): ?string
    {
        return $this->heroImage?->url()
            ?? app(\App\Catalog\ProductLines::class)->productsFor($this, true)->whereNotNull('featured_image')->value('featured_image');
    }

    public function logoUrl(): ?string
    {
        return $this->logo?->url();
    }

    public function url(): string
    {
        return '/lines/'.$this->handle;
    }
}
