<?php

namespace App\Operator\Toolkit;

use App\Models\Store;
use App\Operator\ToolGroup;
use App\Operator\Tools;
use App\Support\Money;

/**
 * Shared helpers of the store-wide toolkit (pricing, inventory, promotions, content, service, orders, ads,
 * testing, tasks). Each area is one ToolGroup; Tools::call() checks its area switch, limit and permission and
 * logs every action with the AI's reason before act() runs, so a group only checks its own guardrails.
 */
abstract class ToolkitGroup extends ToolGroup
{
    protected function store(): Store
    {
        return $this->ctx->store();
    }

    protected function setting(string $key, int $default): int
    {
        return (int) ($this->ctx->settings()['limits'][$key] ?? $default);
    }

    /** A tool definition with its own required fields (Tools::def guesses them from a fixed list) */
    protected static function def(Tools $ctx, string $name, string $description, array $properties, array $required = []): array
    {
        $d = $ctx->def($name, $description, $properties);
        $d['inputSchema']['required'] = array_values(array_intersect(array_keys($properties), [...$required, ...(isset($properties['reason']) ? ['reason'] : [])]));

        return $d;
    }

    protected static function reason(): array
    {
        return ['type' => 'string', 'description' => 'One short sentence, in Chinese, on why this helps the store (shown to the merchant).'];
    }

    /** Minor units → a number the AI reads (12.5) */
    protected static function major(?int $minor): ?float
    {
        return $minor === null ? null : round($minor / 100, 2);
    }

    protected static function money(?int $minor, ?string $currency = null): ?string
    {
        return $minor === null ? null : Money::format($minor).($currency ? ' '.$currency : '');
    }

    /** Margin in percent of a price; null without a cost */
    protected static function margin(int $price, ?float $cost): ?float
    {
        return $price > 0 && $cost !== null ? round(($price - $cost) / $price * 100, 1) : null;
    }
}
