<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Payments\GatewayRegistry;
use App\Support\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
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
                'ready' => match (true) {
                    $gkey === 'mail' => self::mailReady(),
                    in_array($gkey, ['stripe', 'paypal', 'airwallex', 'razorpay', 'momo', 'zalopay'], true) => $configured->has($gkey),
                    default => null,
                },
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

    /** Emails really leave the server: a real mailer, with a host for SMTP */
    private static function mailReady(): bool
    {
        $mailer = (string) config('mail.default');

        return ! in_array($mailer, ['log', 'array', ''], true) && ($mailer !== 'smtp' || filled(config('mail.mailers.smtp.host')));
    }

    /** Send one plain email with the saved settings, so staff see right away whether the SMTP login works. */
    public function testMail(Request $request): JsonResponse
    {
        $data = $request->validate(['to' => ['required', 'email', 'max:200']]);
        if (! self::mailReady()) {
            throw ValidationException::withMessages(['to' => '发信方式还是 log（只写日志，不会真正发出）：请先把 Mailer 设为 smtp 并填写 SMTP 服务器后保存']);
        }
        try {
            Mail::raw("This is a test email from Lumée.

If you can read this, order confirmations, shipping updates and account emails are being sent.

这是一封测试邮件：收到说明订单确认、发货通知和账户邮件可以正常发出。",
                fn ($m) => $m->to($data['to'])->subject('Lumée test email · 测试邮件'));
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['to' => '发送失败：'.mb_substr($e->getMessage(), 0, 300)]);
        }

        return response()->json(['ok' => true, 'message' => '测试邮件已发出，请到 '.$data['to'].' 查收（也看一下垃圾邮件）']);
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
