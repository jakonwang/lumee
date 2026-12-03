<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\StoreResource;
use App\Models\User;
use App\Services\StoreProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request, StoreProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'store_name' => ['required', 'string', 'max:100'],
        ], [
            'email.unique' => __('该邮箱已注册'),
            'password.min' => __('密码至少 8 位'),
        ]);

        $user = DB::transaction(function () use ($data, $provisioner) {
            $user = User::create($data);
            $provisioner->create($user, $data['store_name']);

            return $user;
        });

        return $this->session($user, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => __('邮箱或密码错误')]);
        }

        // Two-step sign-in: no token yet, just a short-lived signed challenge for the code step
        if ($user->two_factor_confirmed_at) {
            return response()->json(['two_factor' => true, 'challenge' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                'id' => $user->id, 'exp' => now()->addMinutes(10)->timestamp,
            ]))]);
        }

        \App\Security\ActivityLog::record('auth.login', null, $user);

        return $this->session($user);
    }

    /** Second step: a code from the authenticator app, or a one-time recovery code. */
    public function twoFactor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:10', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
        ]);
        try {
            $c = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($data['challenge']), true);
        } catch (\Throwable) {
            $c = null;
        }
        $user = is_array($c) && ($c['exp'] ?? 0) >= time() ? User::find($c['id'] ?? 0) : null;
        if (! $user || ! $user->two_factor_confirmed_at) {
            throw ValidationException::withMessages(['code' => __('登录已过期，请重新输入密码')]);
        }

        $ok = false;
        if (! empty($data['code'])) {
            $ok = \App\Security\Totp::verify($user->two_factor_secret, $data['code']);
        } elseif (! empty($data['recovery_code'])) {
            $codes = $user->two_factor_recovery_codes ?? [];
            foreach ($codes as $i => $hash) {
                if (Hash::check(strtolower(trim($data['recovery_code'])), $hash)) {
                    unset($codes[$i]);   // each recovery code works once
                    $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
                    $ok = true;
                    break;
                }
            }
        }
        if (! $ok) {
            throw ValidationException::withMessages(['code' => __('验证码不正确')]);
        }
        \App\Security\ActivityLog::record('auth.login', null, $user);

        return $this->session($user);
    }

    /**
     * Forgot password: emails a reset link to the admin site (valid 60 minutes, one request a minute per account).
     * The answer is the same whether or not the address has an account, so the form can't be used to find out who does.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        Password::broker()->sendResetLink(['email' => $data['email']], function (User $user, string $token) {
            $url = rtrim((string) config('lumee.admin_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
            $before = app()->getLocale();
            app()->setLocale($user->locale ?: 'zh_CN');
            try {
                $subject = __('重置你的 Lumée 后台密码');
                $body = implode("\n", [
                    __('你好 :name，', ['name' => $user->name]), '',
                    __('我们收到了重置你 Lumée 商家后台密码的请求。点击下面的链接设置新密码（60 分钟内有效）：'), '',
                    $url, '',
                    __('如果不是你本人操作，忽略这封邮件即可，你的密码不会改变。'), '', '— Lumée',
                ]);
            } finally {
                app()->setLocale($before);
            }
            rescue(fn () => Mail::raw($body, fn ($m) => $m->to($user->email)->subject($subject)));
        });

        return response()->json(['ok' => true, 'message' => __('如果这个邮箱注册过，我们已发送重置链接，请查收（也看看垃圾邮件）。')]);
    }

    /** Sets a new password with the emailed link; signs the account out everywhere so the old password's sessions end */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'password.min' => __('密码至少 8 位'),
            'password.confirmed' => __('两次输入的密码不一致'),
        ]);

        $status = Password::broker()->reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $user->tokens()->delete();
            \App\Security\ActivityLog::record('auth.password_reset', null, $user);
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => __('重置链接无效或已过期，请重新申请。')]);
        }

        return response()->json(['ok' => true, 'message' => __('密码已更新，请用新密码登录。')]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => [...$user->only('id', 'name', 'email'), 'is_platform_admin' => (bool) $user->is_platform_admin, 'two_factor' => $user->two_factor_confirmed_at !== null],
            'stores' => StoreResource::collection($user->stores()->with('domains')->get()),
        ]);
    }

    private function session(User $user, int $status = 200): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken('admin')->plainTextToken,
            'user' => [...$user->only('id', 'name', 'email'), 'is_platform_admin' => (bool) $user->is_platform_admin],
            'stores' => StoreResource::collection($user->stores()->with('domains')->get()),
        ], $status);
    }
}
