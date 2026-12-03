<?php

namespace App\Support;

/**
 * Queue names. Long work (lead searches, collection, imports, AI manager runs, translations) is tagged SLOW so it
 * can move to a worker of its own. Until the server runs one (makeserver didn't start "queue-slow"), SLOW is the
 * main queue: a queue nobody reads would leave that work waiting forever.
 */
final class Queues
{
    public const SLOW = 'default';
}
