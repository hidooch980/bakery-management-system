<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\NotAGuessablePassword;
use App\Support\BaleAuth;
use App\Support\BaleOtpLogin;
use App\Support\Handsets;
use App\Support\Jalali;
use App\Support\LoginLockout;
use App\Support\LoginName;
use App\Support\PasswordResetBySms;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * How many devices may hold a session at once. Three covers his phone,
     * a second one, and the shop's own — more than that is a key nobody is
     * watching.
     */
    private const MAX_SESSIONS = 3;

    use ApiResponse;

    /**
     * Authenticate a user by email or phone and issue a Sanctum token.
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        $retryAfter = LoginLockout::retryAfterSeconds($data['login']);

        if ($retryAfter > 0) {
            $msg = LoginLockout::lockedMessage($retryAfter);

            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['login' => [$msg]],
                'retry_after_seconds' => $retryAfter,
                'remaining_attempts' => 0,
            ], 429, ['Retry-After' => (string) $retryAfter]);
        }

        // ارقام فارسی، فاصله و ۹۸+ مثل بازیابی رمز یکسان می‌شوند.
        $user = LoginName::findUser($data['login']);

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $state = LoginLockout::recordFailure($data['login']);

            if ($state['locked']) {
                $msg = LoginLockout::lockedMessage($state['retry_after_seconds']);

                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['login' => [$msg]],
                    'retry_after_seconds' => $state['retry_after_seconds'],
                    'remaining_attempts' => 0,
                ], 429, ['Retry-After' => (string) $state['retry_after_seconds']]);
            }

            return response()->json([
                'success' => false,
                'message' => 'اطلاعات ورود نادرست است.',
                'errors' => ['login' => ['اطلاعات ورود نادرست است.']],
                'remaining_attempts' => $state['remaining'],
                'lockout_minutes' => LoginLockout::LOCKOUT_MINUTES,
                'remaining_attempts_message' => LoginLockout::remainingMessage($state['remaining']),
            ], 422);
        }

        if (! $user->is_active) {
            return $this->error('حساب کاربری شما غیرفعال است.', 403);
        }

        LoginLockout::clear($data['login'], (string) $user->phone, (string) $user->email);

        return $this->success(
            $this->issueToken($user, $request, $data['device_name'] ?? null),
            'ورود موفقیت‌آمیز بود.',
        );
    }

    /**
     * درخواست کد یک‌بارمصرف ۶ رقمی برای ورود بدون رمز در پیام‌رسان بله.
     */
    public function requestOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $result = BaleOtpLogin::request($data['phone'], $request->ip());

        if (! $result['ok']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                ...($result['data'] ?? []),
            ], $result['status']);
        }

        return $this->success($result['data'] ?? null, $result['message']);
    }

    /**
     * تأیید کد ۶ رقمی بله و صدور توکن Sanctum.
     */
    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'code' => ['required', 'string', 'max:10'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        $result = BaleOtpLogin::verify($data['phone'], $data['code']);

        if (! $result['ok']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                ...($result['extra'] ?? []),
            ], $result['status']);
        }

        return $this->success(
            $this->issueToken($result['user'], $request, $data['device_name'] ?? null),
            'ورود موفقیت‌آمیز بود.',
        );
    }

    public function me(Request $request): JsonResponse
    {
        return $this->success($this->userPayload($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return $this->success(null, 'خروج انجام شد.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed', new NotAGuessablePassword],
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            return $this->error('رمز عبور فعلی نادرست است.', 422);
        }

        $user->update(['password' => $data['new_password']]);

        // Force re-login on all devices after a password change.
        $user->tokens()->delete();

        return $this->success(null, 'رمز عبور با موفقیت تغییر کرد. لطفاً دوباره وارد شوید.');
    }

    /**
     * «رمزم را فراموش کرده‌ام» — کد از طریق بله (رایگان) یا در نبود بله از طریق پیامک.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        PasswordResetBySms::request($data['phone'], $request->ip());

        return $this->success(
            null,
            'اگر این شماره در سامانه باشد، کد تأیید از طریق بله (یا پیامک) برایتان ارسال شد.',
        );
    }

    /**
     * The code, and a new password.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'string', 'min:8', 'confirmed', new NotAGuessablePassword],
        ]);

        if (! PasswordResetBySms::reset($data['phone'], $data['code'], $data['password'])) {
            return $this->error('کد وارد شده نادرست یا منقضی است.', 422);
        }

        return $this->success(null, 'رمز عبور تغییر کرد. حالا وارد شوید.');
    }

    /**
     * @return array{token: string, user: array<string, mixed>}
     */
    private function issueToken(User $user, Request $request, ?string $rawDeviceName): array
    {
        $deviceName = self::deviceName($rawDeviceName);
        $isNewDevice = ! $user->tokens()->where('name', $deviceName)->exists();

        $user->forceFill(['last_login_at' => now()])->save();
        $this->closeOldestSessions($user);
        $new = $user->createToken($deviceName);

        // Set here as well as in the middleware, so the device list is
        // right from the first request rather than from the second.
        $version = trim((string) $request->header('X-App-Version'));

        if ($version !== '' && preg_match('/^[0-9A-Za-z.+-]{1,20}$/', $version)) {
            $new->accessToken->forceFill(['app_version' => $version])->save();
        }

        if ($isNewDevice) {
            BaleAuth::sendNewDeviceAlert($user, (int) $new->accessToken->id, $deviceName);
        }

        return [
            'token' => $new->plainTextToken,
            'user' => $this->userPayload($user),
        ];
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'is_active' => $user->is_active,
            'roles' => $user->getRoleNames(),
            'permissions' => $user->getAllPermissions()->pluck('name'),
            'bakery_count' => 1 + $user->bakeries()->count(),
        ];
    }

    public function devices(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();

        $devices = $request->user()->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'app_version' => $token->app_version,
                'os_version' => $token->os_version,
                'sdk_int' => $token->sdk_int,
                'can_install_updates' => Handsets::canInstallUpdates($token->sdk_int),
                'is_current' => $current !== null && $token->id === $current->id,
                'last_used_at' => Jalali::dateTime($token->last_used_at),
                'created_at' => Jalali::dateTime($token->created_at),
            ]);

        return $this->success([
            'devices' => $devices,
            'max' => self::MAX_SESSIONS,
        ]);
    }

    public function revokeDevice(Request $request, int $token): JsonResponse
    {
        $row = $request->user()->tokens()->whereKey($token)->first();

        if ($row === null) {
            return $this->error('این دستگاه پیدا نشد.', 404);
        }

        $wasCurrent = $request->user()->currentAccessToken()?->id === $row->id;

        $row->delete();

        return $this->success(
            ['signed_self_out' => $wasCurrent],
            $wasCurrent
                ? 'از این دستگاه خارج شدید.'
                : 'آن دستگاه خارج شد.',
        );
    }

    public function revokeOtherDevices(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();

        $closed = $request->user()->tokens()
            ->when($current !== null, fn ($q) => $q->whereKeyNot($current->id))
            ->delete();

        return $this->success(
            ['closed' => $closed],
            $closed === 0
                ? 'دستگاه دیگری وارد نبود.'
                : 'بقیهٔ دستگاه‌ها خارج شدند.',
        );
    }

    private static function deviceName(?string $sent): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $sent ?? ''));

        return $name === '' ? 'mobile-app' : mb_substr($name, 0, 60);
    }

    private function closeOldestSessions(User $user): void
    {
        $keep = $user->tokens()
            ->orderByDesc('id')
            ->take(self::MAX_SESSIONS - 1)
            ->pluck('id');

        $user->tokens()->whereNotIn('id', $keep)->delete();
    }
}
