<?php

namespace App\Operator;

use App\Models\OperatorRun;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** One day's work of the AI store manager, on the queue (a run takes a few minutes). */
class RunOperator implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public function __construct(public int $runId)
    {
        $this->onQueue(\App\Support\Queues::SLOW);   // long work: its own worker
    }

    public function handle(CurrentStore $current, Operator $operator): void
    {
        $run = OperatorRun::withoutGlobalScope('store')->find($this->runId);
        $store = $run ? Store::find($run->store_id) : null;
        if (! $run || ! $store || $run->status !== 'queued') {
            return;
        }
        $current->set($store);
        try {
            $operator->run($store, $run);
        } finally {
            $current->set(null);
        }
    }

    public function failed(?Throwable $e): void
    {
        OperatorRun::withoutGlobalScope('store')->whereKey($this->runId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'finished_at' => now(), 'error' => '运行超时或中断']);
    }
}
