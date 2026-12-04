<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Payments\GatewayRegistry;
use App\Support\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Ops: payment provider and service keys, set here instead of the server .env.
 * Secrets are never sent back — only whether they are set, where from, and their last 4 characters.
 */
class PlatformSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        $base = rtrim((string) config('app.url'), '/');
        $configured = app(GatewayRegistry::class)->configured();

        return response()->json([
            'groups' => collect(PlatformSettings::GROUPS)->map(fn ($group, $gkey) => [
                'key' => $gkey,
                'label' => $group['label'],
                'webhook_url' => $group['webhook'] ? $base.$group['webhook'] : null,
                'ready' => in_array($gkey, ['stripe', 'paypal', 'airwallex', 'razorpay', 'momo', 'zalopay'], true) ? $configured->has($gkey) : null,
                'fields' => collect($group['fields'])->map(function ($field, $key) {
                    $value = config($key);
                    $secret = $field['type'] === 'secret';

                    return [
                        'key' => $key,
                        'label' => $field['label'],
                        'type' => $field['type'],
                        'env' => $field['env'],
                        'hint' => $field['hint'] ?? null,
                        'options' => $field['options'] ?? null,
                        'source' => PlatformSettings::source($key),
                        'value' => $secret ? null : $value,
                        'preview' => $secret && filled($value) ? '••••'.substr((string) $value, -4) : null,
                    ];
                })->values(),
            ])->values(),
        ]);
    }

    /** values: {config key: new value}. A secret left out is kept; null / '' clears the saved value (back to .env). */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['values' => ['required', 'array']]);
        $fields = PlatformSettings::fields();

        $errors = [];
        foreach ($data['values'] as $key => $value) {
            $field = $fields[$key] ?? null;
            if (! $field) {
                $errors["values.$key"] = 'Unknown setting.';
            } elseif ($value !== null && $field['type'] === 'bool' && ! is_bool($value)) {
                $errors["values.$key"] = 'Must be true or false.';
            } elseif ($value !== null && $field['type'] !== 'bool' && (! is_string($value) || mb_strlen($value) > 2000)) {
                $errors["values.$key"] = 'Invalid value.';
            } elseif ($field['type'] === 'select' && filled($value) && ! in_array($value, $field['options'], true)) {
                $errors["values.$key"] = 'Pick one of: '.implode(', ', $field['options']);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        PlatformSettings::put($data['values']);

        return $this->show();
    }
}
