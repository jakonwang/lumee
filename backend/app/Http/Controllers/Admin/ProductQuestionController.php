<?php

namespace App\Http\Controllers\Admin;

use App\Catalog\ProductQuestions;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Product Q&A moderation (商品 › 问答): list, answer (or AI draft), publish / hide, delete, bulk actions. */
class ProductQuestionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in([...ProductQuestion::STATUSES, 'unanswered'])],
            'product_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $query = ProductQuestion::with('product:id,title,handle')->latest('id');
        $status = $request->input('status');
        if ($status === 'unanswered') {
            $query->whereNull('answer')->where('status', '!=', 'hidden');
        } elseif ($status) {
            $query->where('status', $status);
        }
        if ($p = $request->input('product_id')) {
            $query->where('product_id', (int) $p);
        }
        if ($q = trim((string) $request->input('q'))) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w->where('question', 'like', $like)->orWhere('answer', 'like', $like)->orWhere('name', 'like', $like)->orWhere('email', 'like', $like));
        }
        $page = $query->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (ProductQuestion $q) => $this->row($q)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => ProductQuestion::select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status')
                ->put('unanswered', ProductQuestion::whereNull('answer')->where('status', '!=', 'hidden')->count()),
        ]);
    }

    public function update(Request $request, int $id, ProductQuestions $questions): JsonResponse
    {
        $q = ProductQuestion::findOrFail($id);
        $data = $request->validate([
            'answer' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'status' => ['sometimes', Rule::in(ProductQuestion::STATUSES)],
            'question' => ['sometimes', 'string', 'min:3', 'max:1000'],   // fix a typo before publishing
        ]);
        if (isset($data['question'])) {
            $q->question = trim($data['question']);
            $q->save();
        }
        if (array_key_exists('answer', $data)) {
            $questions->answer($q, (string) $data['answer'], 'user', ($data['status'] ?? 'published') === 'published');
        }
        if (isset($data['status']) && $data['status'] !== $q->status) {
            if ($data['status'] === 'published' && ! $q->answer) {
                throw ValidationException::withMessages(['status' => __('先填写回答再发布')]);
            }
            $q->forceFill(['status' => $data['status']])->save();
            $questions->notify($q);
        }

        return response()->json(['data' => $this->row($q->fresh()->load('product:id,title,handle'))]);
    }

    public function destroy(int $id): JsonResponse
    {
        ProductQuestion::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    public function bulk(Request $request, ProductQuestions $questions): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['publish', 'hide', 'delete'])],
        ]);
        $items = ProductQuestion::whereIn('id', $data['ids'])->get();   // store-scoped
        $done = 0;
        foreach ($items as $q) {
            if ($data['action'] === 'delete') {
                $q->delete();
            } elseif ($data['action'] === 'publish') {
                if (! $q->answer) {
                    continue;   // nothing to show yet
                }
                $q->forceFill(['status' => 'published'])->save();
                $questions->notify($q);
            } else {
                $q->forceFill(['status' => 'hidden'])->save();
            }
            $done++;
        }

        return response()->json(['affected' => $done]);
    }

    /** "AI 起草回答": a draft from the product's own facts (not saved). */
    public function draft(int $id, CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $q = ProductQuestion::findOrFail($id);
        if (! \App\LeadFinder\LeadAi::ready($store)) {
            throw ValidationException::withMessages(['ai' => __('还没有配置 AI（Claude API Key）')]);
        }
        $product = Product::findOrFail($q->product_id);
        try {
            return response()->json(['data' => app(\App\Content\ContentAi::class)->answerQuestion($store, $product, $q->question, $q->locale)]);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['ai' => $e->getMessage()]);
        }
    }

    private function row(ProductQuestion $q): array
    {
        return [
            ...$q->only('id', 'name', 'email', 'locale', 'question', 'answer', 'answered_by', 'status', 'helpful'),
            'product' => $q->product ? $q->product->only('id', 'title', 'handle') : null,
            'answered_at' => $q->answered_at?->toIso8601String(),
            'notified' => (bool) $q->notified_at,
            'created_at' => $q->created_at?->toIso8601String(),
        ];
    }
}
