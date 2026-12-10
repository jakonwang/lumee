<?php

namespace App\Operator;

use App\Models\OperatorAction;
use App\Models\OperatorMessage;
use App\Models\OperatorRun;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Talking to the AI store manager (和 AI 店长对话). A conversation is one OperatorRun of kind 'chat': every reply
 * runs the same tool loop as the scheduled runs (Operator::loop), so the merchant's areas, limits and per-tool
 * permissions apply in the same way, every change is logged under the chat with the manager's reason, approve-level
 * tools only file a request in the approval queue, and the cost counts toward the monthly budget.
 */
class OperatorChat
{
    /** Messages sent to the AI as they are; older ones are summarised into one text block */
    public const HISTORY = 30;

    /** Per message: AI turns and USD (also capped by what is left of the monthly budget) */
    public const MAX_TURNS = 10;

    public const MAX_USD_PER_MESSAGE = 0.5;

    /** A reply that has not moved for this long is treated as failed (a lost queue job) */
    public const STALE_MINUTES = 10;

    public const BUDGET_USED = '本月 AI 预算已用完';

    private const RULES = <<<'TXT'
    Right now you are not on a scheduled run: you are talking to the store owner in the admin's chat.
    - Answer in the owner's language (the language of their last message). Be direct and concrete, use the store's
      real numbers (call the list_* tools to look them up) and keep answers short: a few sentences or a short list.
    - For any change to the store, call the tool: never claim you did something you did not do with a tool.
    - Permissions still apply. A tool set to "approve" only files a request (it answers "pending"): tell the owner it is
      waiting in the approval queue (审批队列). You may call approve-level tools when the owner explicitly asks for it in
      this chat, but they still go through the queue. A tool that answers "blocked" is switched off or at its limit:
      say so plainly and don't try to get around it.
    - When the owner asks for something no tool can do (refunds, payment or shipping settings, deleting things), say
      so and, where it helps, leave a to-do with create_merchant_task.
    - Plain text only: short paragraphs and "- " lists. No tables, no headings, no HTML.
    TXT;

    public function __construct(private Operator $operator) {}

    /** The conversation's title: its first message, on one line */
    public static function title(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), 117);
    }

    /** Is the manager still working on the last message? */
    public static function thinking(OperatorRun $chat): bool
    {
        return in_array($chat->status, ['queued', 'running'], true)
            && ($chat->updated_at === null || $chat->updated_at->gte(now()->subMinutes(self::STALE_MINUTES)));
    }

    /** Answer the owner's message (already stored by the controller; stored here when it isn't). */
    public function reply(Store $store, OperatorRun $chat, string $userText, User $user): OperatorMessage
    {
        $last = OperatorMessage::where('run_id', $chat->id)->latest('id')->first();
        if (! $last || $last->role !== 'user') {
            OperatorMessage::create(['run_id' => $chat->id, 'user_id' => $user->id, 'role' => 'user', 'content' => [['type' => 'text', 'text' => $userText]]]);
        }
        $chat->forceFill(['status' => 'running', 'started_at' => now(), 'finished_at' => null, 'error' => null])->save();
        $before = (int) OperatorAction::where('run_id', $chat->id)->max('id');
        $uses = [];
        $results = [];

        try {
            $settings = OperatorSettings::get($store);
            $left = (float) $settings['max_usd_per_month'] - Operator::monthSpent($store);
            if ($left <= 0) {
                throw new RuntimeException(self::BUDGET_USED);
            }
            $tools = new Tools($store, $chat, $settings);
            $definitions = $tools->definitions();
            if ($settings['web_research']) {
                $definitions[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => 3];
            }
            $system = $this->operator->system($store)."\n\n".self::RULES."\n\n".$this->operator->snapshot($store, $settings, 'chat', $chat);
            $out = $this->operator->loop($store, $chat, $this->history($chat), $definitions, self::MAX_TURNS,
                min(self::MAX_USD_PER_MESSAGE, $left), $tools, $system,
                function (array $call, array $result) use (&$uses, &$results) {
                    $id = $result['action_id'] ?? $result['approval_id'] ?? null;
                    $uses[] = ['type' => 'tool_use', 'name' => $call['name'], 'input' => Memory::preview(array_diff_key((array) $call['input'], ['reason' => 1])),
                        'action_id' => $id ? (int) $id : null, 'status' => $result['status'] ?? 'ok'];
                    $results[] = ['type' => 'tool_result', 'name' => $call['name'], 'status' => $result['status'] ?? 'ok', 'summary' => self::summary($result)];
                });

            $text = trim((string) $out['text']);
            if ($text === '') {
                $text = $uses ? $this->say($userText, '已处理，详情见下面的操作记录。', 'Done — see the actions below.') : $this->say($userText, '（没有回复）', '(no reply)');
            }
            $pending = OperatorAction::where('run_id', $chat->id)->where('id', '>', $before)->where('status', 'pending')->count();
            if ($pending && ! preg_match('/审批|批准|approv/iu', $text)) {
                $text .= "\n\n".$this->say($userText, "有 {$pending} 项操作在审批队列里等你批准。", "{$pending} action(s) are waiting for your approval in the approval queue.");
            }
            if ($out['note']) {
                $text .= "\n\n（".$out['note'].'）';
            }
            $message = $this->keep($chat, $results, [...$uses, ['type' => 'text', 'text' => $text]]);
            $chat->forceFill(['status' => 'done', 'finished_at' => now(), 'summary' => Str::limit($text, 480)])->save();
        } catch (Throwable $e) {
            $e instanceof RuntimeException || report($e);
            $why = $e instanceof RuntimeException ? $e->getMessage() : '系统出错';
            $text = $why === self::BUDGET_USED
                ? $this->say($userText, '本月的 AI 预算已经用完了，这条消息没能处理。可以在「AI 店长 › 目标与权限」里提高每月预算，或者下个月再聊。',
                    "This month's AI budget is used up, so I couldn't handle this message. You can raise the monthly budget under AI manager › Goals & permissions.")
                : $this->say($userText, '抱歉，这条消息没能处理：'.$why, 'Sorry, I couldn\'t handle this message: '.$why);
            $message = $this->keep($chat, $results, [...$uses, ['type' => 'text', 'text' => $text, 'error' => true]]);
            $chat->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => Str::limit($why, 480)])->save();
        }

        return $message;
    }

    /** The conversation for the Messages API: the last HISTORY messages as plain text turns, older ones summarised. */
    public function history(OperatorRun $chat): array
    {
        $all = OperatorMessage::where('run_id', $chat->id)->orderBy('id')->get();
        $older = $all->slice(0, max(0, $all->count() - self::HISTORY));
        $recent = $all->slice($older->count());

        $turns = [];
        foreach ($recent as $m) {
            $role = $m->role === 'user' ? 'user' : 'assistant';
            $text = $this->flatten($m);
            if ($text === '') {
                continue;
            }
            if ($turns && end($turns)['role'] === $role) {
                $turns[count($turns) - 1]['content'] .= "\n\n".$text;
            } else {
                $turns[] = ['role' => $role, 'content' => $text];
            }
        }
        $summary = $this->summarise($older);
        if (! $turns || $turns[0]['role'] !== 'user') {
            array_unshift($turns, ['role' => 'user', 'content' => $summary ?? '(conversation continues)']);
        } elseif ($summary) {
            $turns[0]['content'] = $summary."\n\n".$turns[0]['content'];
        }
        if (end($turns)['role'] !== 'user') {
            $turns[] = ['role' => 'user', 'content' => '(continue)'];
        }

        return $turns;
    }

    /** One message as text; tool calls become short notes so the AI knows what it already did */
    private function flatten(OperatorMessage $m): string
    {
        $parts = [];
        foreach ((array) $m->content as $b) {
            $parts[] = match ($b['type'] ?? '') {
                'text' => trim((string) ($b['text'] ?? '')),
                'tool_use' => '[called '.($b['name'] ?? '?').' → '.($b['status'] ?? 'ok').(! empty($b['action_id']) ? ' #'.$b['action_id'] : '').']',
                'tool_result' => '['.($b['name'] ?? '?').': '.($b['summary'] ?? '').']',
                default => '',
            };
        }

        return trim(implode("\n", array_filter($parts, fn ($p) => $p !== '')));
    }

    private function summarise(Collection $older): ?string
    {
        if ($older->isEmpty()) {
            return null;
        }
        $lines = $older->filter(fn ($m) => $m->role !== 'tool')
            ->map(fn ($m) => ($m->role === 'user' ? 'Owner: ' : 'You: ').Str::limit((string) preg_replace('/\s+/u', ' ', $this->flatten($m)), 200))->all();

        return "Earlier in this conversation (summary):\n".Str::limit(implode("\n", $lines), 4000);
    }

    private function keep(OperatorRun $chat, array $results, array $blocks): OperatorMessage
    {
        if ($results) {
            OperatorMessage::create(['run_id' => $chat->id, 'role' => 'tool', 'content' => $results]);
        }

        return OperatorMessage::create(['run_id' => $chat->id, 'role' => 'assistant', 'content' => $blocks]);
    }

    /** A tool result in one line, for later turns */
    public static function summary(array $out): string
    {
        if (($out['status'] ?? 'ok') !== 'ok') {
            return ($out['status'] ?? 'error').(isset($out['error']) ? ': '.Str::limit((string) $out['error'], 160) : '');
        }
        foreach ($out as $k => $v) {
            if (is_array($v) && $v !== [] && array_is_list($v)) {
                return $k.': '.count($v).' rows';
            }
        }

        return Str::limit(json_encode(array_diff_key($out, ['status' => 1]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '', 200);
    }

    /** Chinese, unless the owner writes in a Latin-script language */
    private function say(string $userText, string $zh, string $en): string
    {
        return preg_match('/\p{sc=Han}/u', $userText) || ! preg_match('/[a-z]/i', $userText) ? $zh : $en;
    }
}
