<?php

namespace App\Operator;

use App\Models\OperatorAction;
use RuntimeException;

/**
 * A group of AI store manager tools added with ToolRegistry::register(). Limits, permissions (auto / approve /
 * off), approval and logging are handled by Tools::call(); a group only describes and runs its tools.
 */
abstract class ToolGroup
{
    public function __construct(protected Tools $ctx) {}

    /** tool => ['area', 'limit', 'period', 'risk', 'default', 'undo', 'label', 'locked'?] (locked: never runs on its own, auto counts as approve) */
    abstract public static function meta(): array;

    /** Tool definitions offered to the AI (Tools only offers those whose area is on and that are not switched off) */
    abstract public function definitions(Tools $ctx, array $settings): array;

    /** @return array{0: array, 1?: ?array, 2?: ?array} result (with 'units' when one call covers several), [type, id] it touched, undo payload */
    abstract public function act(string $name, array $in, int $remaining): array;

    /**
     * A request that needs the merchant's approval: check it (throw RuntimeException to refuse it right away) and
     * add what the merchant should see, e.g. the current price next to the new one. Runs again for real on approval.
     */
    public function propose(string $name, array $in): array
    {
        return $in;
    }

    public function undo(OperatorAction $a): void
    {
        throw new RuntimeException('这个操作无法撤销');
    }
}
