<?php

namespace App\Operator;

use App\Models\OperatorMessage;
use App\Models\OperatorRun;
use App\Models\Store;
use App\Models\User;
use App\Tenancy\CurrentStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** The AI store manager's answer to one chat message, on the queue (the admin polls the conversation). */
class ReplyOperatorChat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $runId, public int $userId) {}

    public function handle(CurrentStore $current, OperatorChat $chat): void
    {
        $run = OperatorRun::withoutGlobalScope('store')->where('kind', 'chat')->find($this->runId);
        $store = $run ? Store::find($run->store_id) : null;
        $user = User::find($this->userId);
        if (! $run || ! $store || ! $user || $run->status !== 'queued') {
            return;
        }
        $current->set($store);
        try {
            $last = OperatorMessage::where('run_id', $run->id)->where('role', 'user')->latest('id')->first();
            $chat->reply($store, $run, $last?->text() ?? '', $user);
        } finally {
            $current->set(null);
        }
    }

    public function failed(?Throwable $e): void
    {
        $run = OperatorRun::withoutGlobalScope('store')->whereKey($this->runId)->whereIn('status', ['queued', 'running'])->first();
        if (! $run) {
            return;
        }
        $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => '运行超时或中断'])->save();
        OperatorMessage::withoutGlobalScope('store')->forceCreate(['store_id' => $run->store_id, 'run_id' => $run->id, 'role' => 'assistant',
            'content' => [['type' => 'text', 'text' => '抱歉，这次回复超时或中断了，请再发一次。', 'error' => true]]]);
    }
}
