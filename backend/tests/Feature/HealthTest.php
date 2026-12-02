<?php

namespace Tests\Feature;

use App\Jobs\QueueHeartbeat;
use App\Support\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** /internal/health: is the scheduler and a queue worker alive? */
class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_scheduler_and_queue_heartbeats(): void
    {
        $get = fn (string $q = '', string $ip = '127.0.0.1') => $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/internal/health'.$q);

        // Nothing has run yet
        $get()->assertStatus(503)->assertJsonPath('ok', false)->assertJsonCount(2, 'problems');

        Heartbeat::beat('schedule');
        (new QueueHeartbeat)->handle();
        $get()->assertOk()->assertJsonPath('ok', true)->assertJsonPath('failed_jobs_24h', 0);

        // A stopped worker shows after 5 minutes
        $this->travel(6)->minutes();
        Heartbeat::beat('schedule');
        $get()->assertStatus(503)->assertJsonPath('problems.0', 'queue worker not running (queue:work)');

        // Hidden from the outside unless the token is passed
        $get('', '203.0.113.9')->assertNotFound();
        config(['lumee.tls_ask_token' => 'secret-token']);
        $get('?token=secret-token', '203.0.113.9')->assertStatus(503);
    }
}
