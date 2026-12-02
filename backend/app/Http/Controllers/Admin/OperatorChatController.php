<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\LeadFinder\LeadAi;
use App\Models\OperatorAction;
use App\Models\OperatorMessage;
use App\Models\OperatorRun;
use App\Operator\OperatorChat;
use App\Operator\ReplyOperatorChat;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Talking to the AI store manager (和 AI 店长对话): conversations are runs of kind 'chat'. A message is answered
 * on the queue (ReplyOperatorChat) and the admin polls the conversation until the manager is no longer thinking.
 */
class OperatorChatController extends Controller
{
    public function index(): JsonResponse
    {
        $chats = OperatorRun::where('kind', 'chat')->latest('id')->limit(20)->get();

        return response()->json(['data' => $chats->map(fn (OperatorRun $r) => $this->summary($r))]);
    }

    public function store(Request $request, CurrentStore $current): JsonResponse
    {
        $text = $this->text($request);
        $this->ready($current);
        $chat = OperatorRun::create(['trigger' => 'chat', 'kind' => 'chat', 'status' => 'queued', 'title' => OperatorChat::title($text)]);
        $this->send($request, $chat, $text);

        return response()->json(['data' => $this->summary($chat->fresh())], 202);
    }

    public function message(Request $request, CurrentStore $current, int $id): JsonResponse
    {
        $text = $this->text($request);
        $chat = OperatorRun::where('kind', 'chat')->findOrFail($id);
        if (OperatorChat::thinking($chat)) {
            throw ValidationException::withMessages(['message' => __('AI 店长还在回复上一条消息，请稍等')]);
        }
        $this->ready($current);
        $chat->forceFill(['status' => 'queued', 'error' => null])->save();
        $this->send($request, $chat, $text);

        return response()->json(['data' => $this->summary($chat->fresh())], 202);
    }

    public function show(int $id): JsonResponse
    {
        $chat = OperatorRun::where('kind', 'chat')->findOrFail($id);
        $messages = OperatorMessage::where('run_id', $chat->id)->orderBy('id')->limit(500)->get();
        $actions = OperatorAction::where('run_id', $chat->id)->oldest('id')->get();

        return response()->json(['data' => [
            ...$this->summary($chat),
            'messages' => $messages->map(fn (OperatorMessage $m) => ['id' => $m->id, 'role' => $m->role, 'content' => $m->content, 'created_at' => $m->created_at]),
            'actions' => $actions->map(fn (OperatorAction $a) => OperatorController::action($a)),
        ]]);
    }

    private function text(Request $request): string
    {
        $text = trim((string) $request->validate(['message' => ['required', 'string', 'max:4000']])['message']);
        if ($text === '') {
            throw ValidationException::withMessages(['message' => __('请输入消息')]);
        }

        return $text;
    }

    private function ready(CurrentStore $current): void
    {
        if (! LeadAi::ready($current->getOrFail())) {
            throw ValidationException::withMessages(['message' => __('请先在「获客雷达 › 设置」里填写 Claude API Key')]);
        }
    }

    private function send(Request $request, OperatorRun $chat, string $text): void
    {
        OperatorMessage::create(['run_id' => $chat->id, 'user_id' => $request->user()?->id, 'role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]]);
        ReplyOperatorChat::dispatch($chat->id, (int) $request->user()->id);
    }

    private function summary(OperatorRun $r): array
    {
        return ['id' => $r->id, 'title' => $r->title, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at,
            'cost_usd' => (float) $r->cost_usd, 'actions_count' => (int) $r->actions_count,
            'status' => OperatorChat::thinking($r) ? 'thinking' : ($r->status === 'failed' || in_array($r->status, ['queued', 'running'], true) ? 'failed' : 'idle'),
            'error' => $r->error];
    }
}
