<?php

namespace App\Support;

/**
 * Queue names. Long work (lead searches, collection, imports, AI manager runs, translations) runs on its own
 * worker ("queue-slow" in .makeserver/compose.yml), so emails, webhooks and the heartbeat never wait behind it.
 */
final class Queues
{
    public const SLOW = 'slow';
}
