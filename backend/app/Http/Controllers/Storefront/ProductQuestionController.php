<?php

namespace App\Http\Controllers\Storefront;

use App\Catalog\ProductQuestions;
use App\Customers\CustomerSession;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Ask a question" on the product page (商品问答) and the "helpful" vote on an answer. */
class ProductQuestionController extends Controller
{
    public function store(Request $request, string $handle, CurrentStore $current, ProductQuestions $questions): RedirectResponse
    {
        $store = $current->getOrFail();
        $product = Product::active()->where('handle', $handle)->firstOrFail();
        $back = redirect("/products/{$product->handle}#qa");

        // Bots fill every field; people never see this one
        if (filled($request->input('website'))) {
            return $back->with('qa_status', __('Thank you! We’ll answer your question soon.'));
        }
        $customer = CustomerSession::user();
        $data = $request->validateWithBag('question', [
            'name' => ['required', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:255'],
            'question' => ['required', 'string', 'min:8', 'max:1000'],
        ], [
            'question.min' => __('Please write your question in a few more words.'),
        ]);
        $data['email'] = $data['email'] ?? $customer?->email;
        $questions->ask($store, $product, $data, $customer);

        return $back->with('qa_status', filled($data['email'])
            ? __('Thank you! We’ll answer your question soon and email you when we do.')
            : __('Thank you! We’ll answer your question soon.'));
    }

    /** One "helpful" per browser per answer (the page remembers it); counts only published answers of this product. */
    public function helpful(string $handle, int $id): JsonResponse
    {
        $product = Product::active()->where('handle', $handle)->firstOrFail();
        $q = ProductQuestion::published()->where('product_id', $product->id)->findOrFail($id);
        $q->increment('helpful');

        return response()->json(['helpful' => $q->helpful]);
    }
}
