<?php

namespace Tests\Feature;

use App\Models\BaleLoginCode;
use App\Models\BaleSetting;
use App\Models\User;
use App\Support\LoginLockout;
use App\Support\Sms;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AdvancedLoginAndBaleOtpTest extends TestCase
{
    use RefreshDatabase;

    private User $linkedUser;

    private User $unlinkedUser;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);

        $this->linkedUser = User::factory()->create([
            'name' => 'مدیر خبازی',
            'phone' => '09151234567',
            'password' => Hash::make('StrongPass#99'),
            'is_active' => true,
            'bale_chat_id' => '11223344',
        ]);
        $this->linkedUser->assignRole('admin');

        $this->unlinkedUser = User::factory()->create([
            'name' => 'کاربر بدون بله',
            'phone' => '09159876543',
            'password' => Hash::make('AnotherPass#88'),
            'is_active' => true,
            'bale_chat_id' => null,
        ]);
        $this->unlinkedUser->assignRole('seller');

        BaleSetting::acrossBakeries()->updateOrCreate(
            ['bakery_id' => $this->linkedUser->bakery_id],
            [
                'bot_token' => 'test-bale-bot-token',
                'chat_id' => '999999',
                'deliver_via_bale' => true,
            ],
        );

        Http::fake([
            'https://tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
        ]);

        Sms::fake();
    }

    protected function tearDown(): void
    {
        Sms::stopFaking();
        Cache::flush();

        parent::tearDown();
    }

    /** @return array<int, array<string, mixed>> */
    private function baleRequests(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    private function extractSixDigitCode(string $text): string
    {
        preg_match('/(\d{6})/', Sms::latinDigits($text), $m);
        $this->assertNotEmpty($m, 'کد ۶ رقمی در متن بله پیدا نشد: '.$text);

        return $m[1];
    }

    // --------------------------------------------------------- Bale OTP Login

    public function test_bale_otp_request_and_verify_issues_token_and_burns_code(): void
    {
        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '۰۹۱۵ ۱۲۳ ۴۵۶۷',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.expires_in_seconds', 300);

        $this->assertSame(1, BaleLoginCode::count());

        $sent = $this->baleRequests();
        $this->assertCount(1, $sent);
        $this->assertSame('11223344', (string) $sent[0]['chat_id']);

        $code = $this->extractSixDigitCode((string) $sent[0]['text']);
        $this->assertNotSame($code, BaleLoginCode::first()->code_hash);

        // Verify using Persian digits
        $persianCode = LoginLockout::persianDigits($code);

        $verify = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '+989151234567',
            'code' => $persianCode,
            'device_name' => 'Samsung A55',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $this->linkedUser->id);

        $token = $verify->json('data.token');
        $this->assertNotEmpty($token);

        // Reusing the same code fails
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '09151234567',
            'code' => $code,
        ])->assertStatus(422);
    }

    public function test_bale_otp_request_does_not_leak_unregistered_or_unlinked_phones(): void
    {
        $linked = $this->postJson('/api/v1/auth/otp/request', ['phone' => '09151234567'])->assertOk()->json('message');
        $unlinked = $this->postJson('/api/v1/auth/otp/request', ['phone' => '09159876543'])->assertOk()->json('message');
        $unknown = $this->postJson('/api/v1/auth/otp/request', ['phone' => '09190000000'])->assertOk()->json('message');

        $this->assertSame($linked, $unlinked);
        $this->assertSame($linked, $unknown);

        // Only the linked user actually triggered a Bale message
        $this->assertCount(1, $this->baleRequests());
    }

    public function test_bale_otp_rejects_expired_code(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '09151234567'])->assertOk();
        $code = $this->extractSixDigitCode((string) $this->baleRequests()[0]['text']);

        $this->travel(6)->minutes();

        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '09151234567',
            'code' => $code,
        ])->assertStatus(422);
    }

    // ----------------------------------------- Free Password Reset via Bale

    public function test_forgot_password_uses_bale_first_for_linked_user_without_sending_sms(): void
    {
        $this->postJson('/api/v1/forgot-password', [
            'phone' => '09151234567',
        ])->assertOk();

        $baleMessages = $this->baleRequests();
        $this->assertCount(1, $baleMessages);
        $this->assertSame('11223344', (string) $baleMessages[0]['chat_id']);
        $this->assertCount(0, Sms::sent(), 'وقتی بله وصل است نباید پیامک پولی ارسال شود');

        $code = $this->extractSixDigitCode((string) $baleMessages[0]['text']);

        $this->postJson('/api/v1/reset-password', [
            'phone' => '09151234567',
            'code' => $code,
            'password' => 'BrandNewPass#77',
            'password_confirmation' => 'BrandNewPass#77',
        ])->assertOk();

        $this->assertTrue(Hash::check('BrandNewPass#77', $this->linkedUser->fresh()->password));
    }

    public function test_forgot_password_falls_back_to_sms_when_user_has_no_bale(): void
    {
        $this->postJson('/api/v1/forgot-password', [
            'phone' => '09159876543',
        ])->assertOk();

        $this->assertCount(0, $this->baleRequests());
        $this->assertCount(1, Sms::sent());
    }

    // ----------------------------------------- Smart Per-Account Lockout

    public function test_account_locks_for_ten_minutes_after_five_wrong_passwords_without_blocking_other_accounts(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $expectedRemaining = 5 - $i;

            $this->postJson('/api/v1/login', [
                'login' => $i === 2 ? '۰۹۱۵۱۲۳۴۵۶۷' : '09151234567',
                'password' => 'wrong-pass',
            ])
                ->assertStatus(422)
                ->assertJsonPath('message', 'اطلاعات ورود نادرست است.')
                ->assertJsonPath('remaining_attempts', $expectedRemaining)
                ->assertJsonPath('lockout_minutes', 10);
        }

        // 5th wrong attempt triggers 10-minute lockout (HTTP 429)
        $locked = $this->postJson('/api/v1/login', [
            'login' => '+989151234567',
            'password' => 'wrong-pass',
        ])
            ->assertStatus(429)
            ->assertJsonPath('remaining_attempts', 0);

        $this->assertGreaterThanOrEqual(590, (int) $locked->json('retry_after_seconds'));

        // Even the correct password is blocked while locked
        $this->postJson('/api/v1/login', [
            'login' => '09151234567',
            'password' => 'StrongPass#99',
        ])->assertStatus(429);

        // Another user from the SAME IP can still log in!
        $this->postJson('/api/v1/login', [
            'login' => '09159876543',
            'password' => 'AnotherPass#88',
        ])->assertOk();

        // After 10 minutes, the locked account can log in again
        $this->travel(11)->minutes();

        $this->postJson('/api/v1/login', [
            'login' => '09151234567',
            'password' => 'StrongPass#99',
        ])->assertOk();
    }

    // ----------------------------- New Device Alert + "It Was Not Me" Revoke

    public function test_new_device_login_sends_bale_alert_with_signed_revoke_button_that_revokes_token(): void
    {
        $login = $this->postJson('/api/v1/login', [
            'login' => '09151234567',
            'password' => 'StrongPass#99',
            'device_name' => 'Xiaomi Redmi Note 13',
        ])->assertOk();

        $plainToken = $login->json('data.token');
        $this->assertNotEmpty($plainToken);

        // Verify Bale alert was sent with inline keyboard button
        $messages = $this->baleRequests();
        $this->assertCount(1, $messages);
        $this->assertSame('11223344', (string) $messages[0]['chat_id']);
        $this->assertStringContainsString('Xiaomi Redmi Note 13', (string) $messages[0]['text']);

        $markup = json_decode((string) ($messages[0]['reply_markup'] ?? '{}'), true);
        $revokeUrl = $markup['inline_keyboard'][0][0]['url'] ?? null;
        $this->assertNotNull($revokeUrl);
        $this->assertStringContainsString('/auth/revoke-device/', $revokeUrl);

        // Logging in again from the SAME device name does not send a duplicate alert
        $this->postJson('/api/v1/login', [
            'login' => '09151234567',
            'password' => 'StrongPass#99',
            'device_name' => 'Xiaomi Redmi Note 13',
        ])->assertOk();
        $this->assertCount(1, $this->baleRequests());

        // Token currently works
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v1/me')
            ->assertOk();

        // Tampered signature is rejected with 403 and does not delete token
        $this->get($revokeUrl.'tampered')->assertStatus(403);
        $this->assertNotNull(PersonalAccessToken::findToken($plainToken));

        // Valid signed link immediately revokes the token and shows Persian confirmation
        $this->get($revokeUrl)
            ->assertOk()
            ->assertSee('دستگاه با موفقیت خارج شد');

        $this->assertNull(PersonalAccessToken::findToken($plainToken));

        // Clicking again safely indicates already revoked
        $this->get($revokeUrl)
            ->assertOk()
            ->assertSee('این دستگاه قبلاً خارج شده است');
    }
}
