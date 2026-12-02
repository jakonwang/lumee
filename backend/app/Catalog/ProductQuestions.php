<?php

namespace App\Catalog;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\Store;
use App\Notifications\QuestionAnsweredMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Public product Q&A (商品问答). Shoppers ask on the product page (always pending: nothing shows until the store
 * answers), the merchant answers in admin › 商品 › 问答 (optionally from an AI draft) or the AI store manager answers
 * (App\Operator\Toolkit\Service: answer_questions, auto-published only when the merchant allows it). Published answers
 * show on the product page with FAQPage structured data; the asker gets one email when their question is answered.
 */
class ProductQuestions
{
    public const MAX_SHOWN = 50;

    public function ask(Store $store, Product $product, array $data, ?Customer $customer): ProductQuestion
    {
        return ProductQuestion::create([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'customer_id' => $customer?->id,
            'name' => Str::limit(trim((string) $data['name']), 80, ''),
            'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null,
            'locale' => app(\App\I18n\Localization::class)->locale(),
            'question' => Str::limit(trim((string) $data['question']), 1000, ''),
            'status' => 'pending',
        ]);
    }

    /**
     * Answer (or change the answer of) a question. Publishing is the default; $publish = false keeps it pending
     * (an AI draft waiting for the merchant). Emails the asker once, the first time a published answer exists.
     */
    public function answer(ProductQuestion $q, string $answer, string $by = 'user', bool $publish = true): ProductQuestion
    {
        $answer = trim($answer);
        $q->forceFill([
            'answer' => $answer === '' ? null : Str::limit($answer, 3000, ''),
            'answered_by' => $answer === '' ? null : (in_array($by, ProductQuestion::ANSWERED_BY, true) ? $by : 'user'),
            'answered_at' => $answer === '' ? null : now(),
            'status' => $answer === '' ? 'pending' : ($publish ? 'published' : $q->status),
        ])->save();
        $this->notify($q);

        return $q;
    }

    /** "Your question was answered" — once, only for a published answer and a real address. */
    public function notify(ProductQuestion $q): void
    {
        if ($q->notified_at || $q->status !== 'published' || ! $q->answer || ! $q->email
            || ! filter_var($q->email, FILTER_VALIDATE_EMAIL) || str_ends_with($q->email, '.invalid')) {
            return;
        }
        $store = Store::find($q->store_id);
        $product = Product::withoutGlobalScope('store')->find($q->product_id);
        if (! $store || ! $product) {
            return;
        }
        try {
            $locale = $q->locale ?: \App\I18n\Localization::storeDefault($store);
            app(\App\I18n\Localization::class)->within($store, $locale, fn () => Mail::to($q->email)->locale($locale)
                ->send(new QuestionAnsweredMail($store, $product, $q)));
            $q->forceFill(['notified_at' => now()])->save();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Published Q&A of a product: most helpful first, then newest. */
    public function published(Product $product, int $limit = self::MAX_SHOWN): Collection
    {
        return ProductQuestion::published()->where('product_id', $product->id)
            ->orderByDesc('helpful')->orderByDesc('answered_at')->orderByDesc('id')->limit($limit)->get();
    }

    /** schema.org FAQPage for the published Q&A (Google rich results). */
    public function structured(Collection $questions): ?array
    {
        if ($questions->isEmpty()) {
            return null;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $questions->take(20)->map(fn (ProductQuestion $q) => [
                '@type' => 'Question',
                'name' => Str::limit($q->question, 300),
                'answerCount' => 1,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => Str::limit((string) $q->answer, 1000), 'dateCreated' => $q->answered_at?->toIso8601String()],
            ])->values()->all(),
        ];
    }

    /**
     * What the AI may use to answer: the product's own facts (description, specs, highlights, materials, care,
     * certifications, options). Shared by the admin "AI draft" button and the AI store manager.
     */
    public static function facts(Product $product): array
    {
        $raw = fn (string $f) => $product->getRawOriginal($f);
        $text = fn ($html) => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(str_replace(['<br>', '</p>', '</li>'], "\n", (string) $html)))), 0, 3000);
        $specs = collect(app(ProductSpecs::class)->groupedFor($product))
            ->flatMap(fn ($g) => collect($g['rows'] ?? [])->map(fn ($r) => ($r['name'] ?? '').': '.($r['value'] ?? '')))->filter()->values()->all();

        return array_filter([
            'title' => $raw('title'),
            'type' => $raw('product_type'),
            'description' => $text($raw('description')),
            'specs' => $specs,
            'highlights' => (array) $product->highlights,
            'materials' => $raw('materials'),
            'care' => $raw('care'),
            'certifications' => (array) $product->certifications,
            'options' => $product->options()->get(['name', 'values'])->map->only('name', 'values')->all(),
        ]);
    }
}
