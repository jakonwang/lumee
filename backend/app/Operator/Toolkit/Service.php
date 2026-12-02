<?php

namespace App\Operator\Toolkit;

use App\Models\Customer;
use App\Models\OperatorAction;
use App\Models\Order;
use App\Models\ProductQuestion;
use App\Models\ProductReview;
use App\Operator\Tools;
use App\Reviews\Reviews;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Customer service (评论回复 / 客户消息): replies to product reviews in the reviewer's language (positive ones on its
 * own, low ratings after the merchant's approval), moderation of spam, and messages to customers, which are only
 * drafts until the merchant approves them (the tool is locked to approval and is sent on approve, never before).
 * Product Q&A (商品问答): answers shoppers' public questions from the product's own facts; published on its own only
 * when the merchant set answer_questions to "auto", otherwise each batch waits in the approval queue.
 */
class Service extends ToolkitGroup
{
    /** No promise of money back in a public reply: refunds are the merchant's decision */
    private const REFUND_WORDS = '/refund|money back|退款|退钱|reembols|rembours|rückerstatt|erstatt|rimbors|terugbetal|返金|환불/iu';

    public static function meta(): array
    {
        return [
            'list_reviews_to_answer' => ['area' => 'service', 'risk' => 'read', 'label' => '查看待回复评论'],
            'reply_review_positive' => ['area' => 'service', 'limit' => 'review_replies_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '回复好评'],
            'reply_review_negative' => ['area' => 'service', 'limit' => 'review_replies_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => true, 'label' => '回复差评'],
            'moderate_review' => ['area' => 'service', 'limit' => 'review_replies_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => true, 'label' => '审核评论'],
            'list_open_questions' => ['area' => 'service', 'risk' => 'read', 'label' => '查看待回答的商品问答'],
            'answer_questions' => ['area' => 'service', 'limit' => 'answers_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'approve', 'undo' => true, 'label' => '回答商品问答'],
            'draft_customer_message' => ['area' => 'service', 'limit' => 'customer_messages_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => false, 'locked' => true, 'label' => '给客户发消息'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        $reply = ['review_id' => ['type' => 'integer'], 'reply' => ['type' => 'string', 'description' => 'In the review\'s language (locale), 1–4 sentences, signed as the store'], 'reason' => self::reason()];

        return [
            self::def($ctx, 'list_reviews_to_answer', 'Product reviews without a reply yet (published or waiting for moderation), lowest ratings first: rating, language, title, text, product.', []),
            self::def($ctx, 'reply_review_positive', 'Reply publicly to a review rated 4–5 stars: thank the customer specifically, in the review\'s language.', $reply, ['review_id', 'reply']),
            self::def($ctx, 'reply_review_negative', 'Reply publicly to a review rated 1–3 stars: honest, calm, no excuses, invite them to contact the store. Never promise a refund, replacement or money (the merchant decides those).', $reply, ['review_id', 'reply']),
            self::def($ctx, 'moderate_review', 'Publish a pending review, or hide one that is spam, abusive or not about the product. Never hide a review only because it is negative.', [
                'review_id' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['published', 'hidden']], 'reason' => self::reason(),
            ], ['review_id', 'status']),
            self::def($ctx, 'list_open_questions', 'Shoppers\' public product questions without an answer yet, oldest first, each with the product\'s own facts (description, specs, materials, care, certifications, options) to answer from.', []),
            self::def($ctx, 'answer_questions', 'Answer up to 10 product questions from list_open_questions. Each answer is public on the product page and emailed to the asker: in the question\'s language, 1–4 sentences, ONLY from the product facts given. If the facts don\'t answer it, don\'t answer — create a merchant task instead. Never promise refunds, discounts, delivery dates or stock.', [
                'answers' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['question_id', 'answer'],
                    'properties' => ['question_id' => ['type' => 'integer'], 'answer' => ['type' => 'string']]]],
                'reason' => self::reason(),
            ], ['answers']),
            self::def($ctx, 'draft_customer_message', 'Draft an email to one customer (about their order, e.g. a delay or a question). It is only a draft: the merchant reads it and it is sent once approved. Write in the customer\'s language; never promise refunds or compensation.', [
                'order_id' => ['type' => ['integer', 'null']], 'customer_id' => ['type' => ['integer', 'null']],
                'subject' => ['type' => 'string'], 'body' => ['type' => 'string', 'description' => 'Plain text'], 'reason' => self::reason(),
            ], ['subject', 'body']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_reviews_to_answer' => [$this->toAnswer()],
            'list_open_questions' => [$this->openQuestions()],
            'answer_questions' => $this->answerQuestions($in),
            'reply_review_positive' => $this->reply($in, true),
            'reply_review_negative' => $this->reply($in, false),
            'moderate_review' => $this->moderate($in),
            'draft_customer_message' => $this->send($in),
        };
    }

    public function propose(string $name, array $in): array
    {
        match ($name) {
            'reply_review_positive', 'reply_review_negative' => $this->checkReply($in, $name === 'reply_review_positive'),
            'moderate_review' => ProductReview::find((int) ($in['review_id'] ?? 0)) ?? throw new RuntimeException('找不到这条评论'),
            'answer_questions' => $in['answers'] = $this->checkAnswers($in),
            'draft_customer_message' => $in['to'] = $this->recipient($in)[0],
            default => null,
        };

        return $in;
    }

    public function undo(OperatorAction $a): void
    {
        $u = (array) $a->undo;
        if ($a->tool === 'answer_questions') {
            foreach ((array) ($u['questions'] ?? []) as $prev) {
                ProductQuestion::whereKey((int) ($prev['id'] ?? 0))->first()?->forceFill(array_intersect_key($prev, array_flip(['answer', 'answered_by', 'answered_at', 'status'])))->save();
            }

            return;
        }
        $r = ProductReview::find((int) ($u['review_id'] ?? 0)) ?? throw new RuntimeException('评论已经不存在了');
        if (array_key_exists('status', $u)) {
            $r->forceFill(['status' => $u['status']])->save();
            app(Reviews::class)->recount($r->product_id);
        } else {
            $r->forceFill(['reply' => $u['reply'] ?? null, 'replied_at' => $u['replied_at'] ?? null])->save();
        }
    }

    private function toAnswer(): array
    {
        return ['reviews' => ProductReview::with('product:id,title')->whereIn('status', ['published', 'pending'])->whereNull('reply')
            ->orderBy('rating')->latest('id')->limit(20)->get()
            ->map(fn ($r) => ['review_id' => $r->id, 'rating' => $r->rating, 'status' => $r->status, 'language' => $r->locale, 'author' => $r->author,
                'title' => $r->title, 'body' => Str::limit((string) $r->body, 600), 'verified' => (bool) $r->verified, 'product' => $r->product?->title,
                'tool' => $r->rating <= 3 ? 'reply_review_negative' : 'reply_review_positive'])->all()];
    }

    private function openQuestions(): array
    {
        $qs = ProductQuestion::with('product')->whereNull('answer')->where('status', 'pending')->oldest('id')->limit(15)->get();
        $facts = [];

        return ['questions' => $qs->map(function (ProductQuestion $q) use (&$facts) {
            $p = $q->product;

            return ['question_id' => $q->id, 'language' => $q->locale, 'question' => Str::limit($q->question, 600), 'asked' => $q->created_at?->toDateString(),
                'product' => $p?->title, 'product_facts' => $p ? ($facts[$p->id] ??= \App\Catalog\ProductQuestions::facts($p)) : null];
        })->values()->all(), 'tool' => 'answer_questions'];
    }

    /** @return array<int, array{question_id: int, answer: string}> */
    private function checkAnswers(array $in): array
    {
        $list = array_slice((array) ($in['answers'] ?? []), 0, 10);
        if (! $list) {
            throw new RuntimeException('没有要回答的问题');
        }
        $out = [];
        foreach ($list as $row) {
            $q = ProductQuestion::find((int) ($row['question_id'] ?? 0)) ?? throw new RuntimeException('找不到问题 #'.($row['question_id'] ?? '?'));
            if ($q->answer) {
                throw new RuntimeException("问题 #{$q->id} 已经回答过了");
            }
            if ($q->status === 'hidden') {
                throw new RuntimeException("问题 #{$q->id} 已被商家隐藏");
            }
            $answer = trim((string) ($row['answer'] ?? ''));
            if (mb_strlen($answer) < 2 || mb_strlen($answer) > 1500) {
                throw new RuntimeException("问题 #{$q->id} 的回答要在 2–1500 个字符之间");
            }
            if (preg_match(self::REFUND_WORDS, $answer)) {
                throw new RuntimeException("问题 #{$q->id} 的回答不能承诺退款（退款由商家决定），请改写");
            }
            $out[$q->id] = ['question_id' => $q->id, 'answer' => $answer, 'question' => Str::limit($q->question, 200)];
        }

        return array_values($out);
    }

    private function answerQuestions(array $in): array
    {
        $rows = $this->checkAnswers($in);
        $svc = app(\App\Catalog\ProductQuestions::class);
        $undo = [];
        $product = null;
        foreach ($rows as $row) {
            $q = ProductQuestion::find($row['question_id']);
            $undo[] = ['id' => $q->id, 'answer' => $q->answer, 'answered_by' => $q->answered_by, 'answered_at' => $q->answered_at?->toDateTimeString(), 'status' => $q->status];
            $svc->answer($q, $row['answer'], 'ai', true);
            $product ??= $q->product_id;
        }

        return [['answered' => count($rows), 'question_ids' => array_column($rows, 'question_id'), 'units' => count($rows)], $product ? ['product', $product] : null, ['questions' => $undo]];
    }

    private function checkReply(array $in, bool $positive): ProductReview
    {
        $r = ProductReview::find((int) ($in['review_id'] ?? 0)) ?? throw new RuntimeException('找不到这条评论');
        if ($positive && $r->rating <= 3) {
            throw new RuntimeException('这是 3 星及以下的评论，请用 reply_review_negative（需要商家审批）');
        }
        if (! $positive && $r->rating > 3) {
            throw new RuntimeException('这是好评，请用 reply_review_positive');
        }
        if ($r->reply) {
            throw new RuntimeException('这条评论已经回复过了');
        }
        $reply = trim((string) ($in['reply'] ?? ''));
        if ($reply === '' || mb_strlen($reply) > 2000) {
            throw new RuntimeException('回复要在 1–2000 个字符之间');
        }
        if (preg_match(self::REFUND_WORDS, $reply)) {
            throw new RuntimeException('公开回复里不能承诺退款（退款由商家决定），请改写');
        }

        return $r;
    }

    private function reply(array $in, bool $positive): array
    {
        $r = $this->checkReply($in, $positive);
        $undo = ['review_id' => $r->id, 'reply' => $r->reply, 'replied_at' => $r->replied_at?->toDateTimeString()];
        $r->forceFill(['reply' => trim((string) $in['reply']), 'replied_at' => now()])->save();

        return [['review_id' => $r->id, 'rating' => $r->rating, 'reply' => Str::limit($r->reply, 200)], ['product', $r->product_id], $undo];
    }

    private function moderate(array $in): array
    {
        $r = ProductReview::find((int) ($in['review_id'] ?? 0)) ?? throw new RuntimeException('找不到这条评论');
        $status = in_array($in['status'] ?? '', ['published', 'hidden'], true) ? $in['status'] : throw new RuntimeException('状态只能是 published 或 hidden');
        $from = $r->status;
        $r->forceFill(['status' => $status])->save();
        app(Reviews::class)->recount($r->product_id);

        return [['review_id' => $r->id, 'rating' => $r->rating, 'from' => $from, 'review_status' => $status], ['product', $r->product_id], ['review_id' => $r->id, 'status' => $from]];
    }

    /** @return array{0: string, 1: ?Order, 2: ?Customer} */
    private function recipient(array $in): array
    {
        $order = ! empty($in['order_id']) ? (Order::find((int) $in['order_id']) ?? throw new RuntimeException('找不到这个订单')) : null;
        $customer = ! empty($in['customer_id']) ? (Customer::find((int) $in['customer_id']) ?? throw new RuntimeException('找不到这个客户')) : $order?->customer;
        $email = (string) ($order?->email ?: $customer?->email);
        if (! $order && ! $customer) {
            throw new RuntimeException('需要 order_id 或 customer_id');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || str_ends_with($email, '.invalid')) {
            throw new RuntimeException('这个客户没有可用的邮箱');
        }
        if (trim((string) ($in['subject'] ?? '')) === '' || trim((string) ($in['body'] ?? '')) === '') {
            throw new RuntimeException('需要邮件标题和正文');
        }

        return [$email, $order, $customer];
    }

    /** Runs only after the merchant approved the draft (the tool is locked to approval) */
    private function send(array $in): array
    {
        [$email, $order, $customer] = $this->recipient($in);
        $store = $this->store();
        $subject = Str::limit(trim((string) $in['subject']), 150, '');
        $body = Str::limit(trim((string) $in['body']), 5000, '');
        Mail::raw($body."\n\n— ".$store->name, fn ($m) => $m->to($email)->subject($subject));
        $order?->log('note', __('AI 店长起草、商家批准后发给客户的邮件：:p0', ['p0' => $subject]));

        return [['to' => $email, 'subject' => $subject, 'order' => $order?->name()], $order ? ['order', $order->id] : ($customer ? ['customer', $customer->id] : null)];
    }
}
