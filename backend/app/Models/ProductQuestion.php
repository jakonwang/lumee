<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shopper's public question about a product and the store's answer (商品问答). See App\Catalog\ProductQuestions. */
class ProductQuestion extends Model
{
    use BelongsToStore;

    public const STATUSES = ['pending', 'published', 'hidden'];

    public const ANSWERED_BY = ['user', 'ai'];

    protected $fillable = [
        'store_id', 'product_id', 'customer_id', 'name', 'email', 'locale', 'question', 'answer',
        'answered_by', 'answered_at', 'notified_at', 'status', 'helpful',
    ];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'notified_at' => 'datetime', 'helpful' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopePublished(Builder $q): Builder
    {
        return $q->where('status', 'published')->whereNotNull('answer');
    }

    /** "Anna K." — first name and initial, never the email. */
    public function displayName(): string
    {
        $parts = preg_split('/\s+/u', trim($this->name)) ?: [];
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1).'.' : '';

        return trim($first.' '.$last) ?: __('Customer');
    }
}
