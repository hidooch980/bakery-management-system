<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\RequestPasswordResetBySms;
use App\Models\PasswordResetCode;
use App\Models\User;
use App\Support\Sms;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * ورود با شماره همان‌طور که آدم می‌نویسد، در اپ و پنل؛ و بازیابی رمز با
 * پیامک در صفحهٔ ورود پنل.
 *
 * بازیابی رمز شماره را یکسان می‌کرد و ورود نمی‌کرد: «۰۹۱۵…» با صفحه‌کلید
 * فارسی یا «۹۸+» با رمز درست هم «اطلاعات ورود نادرست است» می‌گرفت. پنل
 * شماره را اصلاً نمی‌پذیرفت و راه بازیابی نداشت.
 */
class LoginTakesTheNumberAsPeopleTypeItTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $baker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);

        $this->owner = User::factory()->create([
            'is_active' => true,
            'email' => 'owner@bakery.test',
            'phone' => '09151234567',
            'password' => 'owner-pass-4821',
        ]);
        $this->owner->assignRole('admin');

        $this->baker = User::factory()->create([
            'is_active' => true,
            'phone' => '09157654321',
            'password' => 'baker-pass-4821',
        ]);
        $this->baker->assignRole('dough_maker');

        Sms::fake();
    }

    protected function tearDown(): void
    {
        Sms::stopFaking();

        parent::tearDown();
    }

    private function apiLogin(string $login, string $password = 'owner-pass-4821')
    {
        return $this->postJson('/api/v1/login', ['login' => $login, 'password' => $password]);
    }

    public function test_the_app_accepts_the_number_written_any_usual_way(): void
    {
        foreach (['09151234567', '۰۹۱۵۱۲۳۴۵۶۷', '٠٩١٥١٢٣٤٥٦٧', '0915 123 4567', ' 09151234567 ', '+989151234567', '00989151234567', '9151234567', 'owner@bakery.test', ' owner@bakery.test '] as $written) {
            $this->app['auth']->forgetGuards();
            $this->apiLogin($written)->assertOk()->assertJsonPath('data.user.id', $this->owner->id);
            // سقف پنج در دقیقه برای هر نشانی؛ اینجا امتحانِ شکل‌هاست نه سقف.
            $this->app['cache']->store()->clear();
        }
    }

    public function test_a_wrong_password_is_still_refused_whatever_the_number_looks_like(): void
    {
        $this->apiLogin('۰۹۱۵۱۲۳۴۵۶۷', 'not-the-password')
            ->assertStatus(422)
            ->assertJsonPath('message', 'اطلاعات ورود نادرست است.');
        $this->apiLogin('09151234568')->assertStatus(422);
    }

    public function test_too_many_attempts_are_still_stopped_and_say_so_in_persian(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->apiLogin('09151234567', 'wrong')->assertStatus(422);
        }

        $response = $this->apiLogin('09151234567', 'wrong')->assertStatus(429);

        $this->assertStringContainsString('قفل شده است', $response->json('message'));
        $this->assertStringContainsString('دقیقهٔ دیگر', $response->json('message'));
        $this->assertFalse($response->json('success'));
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    public function test_the_panel_accepts_a_number_as_well_as_the_email(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach (['۰۹۱۵۱۲۳۴۵۶۷', '+98 915 123 4567', 'owner@bakery.test'] as $written) {
            Livewire::test(Login::class)
                ->set('data.email', $written)
                ->set('data.password', 'owner-pass-4821')
                ->call('authenticate')
                ->assertHasNoErrors();

            $this->assertAuthenticatedAs($this->owner);
            auth()->logout();
            $this->app['cache']->store()->clear();
        }
    }

    public function test_the_panel_still_refuses_a_wrong_password_and_non_admins(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(Login::class)
            ->set('data.email', '09151234567')
            ->set('data.password', 'wrong')
            ->call('authenticate')
            ->assertHasErrors(['data.email']);

        Livewire::test(Login::class)
            ->set('data.email', '09157654321')
            ->set('data.password', 'baker-pass-4821')
            ->call('authenticate')
            ->assertHasErrors(['data.email']);

        $this->assertGuest();
    }

    public function test_the_panel_login_page_links_to_recovery_by_text(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('ایمیل یا شمارهٔ همراه')
            ->assertSee('/admin/password-reset/request', false);

        $this->get('/admin/password-reset/request')
            ->assertOk()
            ->assertSee('بازیابی رمز با پیامک');
    }

    public function test_the_panel_recovers_a_password_by_text(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->owner->createToken('phone');

        $page = Livewire::test(RequestPasswordResetBySms::class)
            ->set('data.phone', '۰۹۱۵ ۱۲۳ ۴۵۶۷')
            ->call('request')
            ->assertSet('codeRequested', true);

        $this->assertCount(1, Sms::sent());
        $this->assertSame('09151234567', Sms::sent()[0]['phone']);
        preg_match('/(\d{6})/', Sms::sent()[0]['message'], $m);

        $page->set('data.code', $m[1] === '000000' ? '111111' : '000000')
            ->set('data.password', 'brand-new-7731')
            ->set('data.passwordConfirmation', 'brand-new-7731')
            ->call('request')
            ->assertHasErrors(['data.code']);
        $this->assertSame(1, PasswordResetCode::first()->attempts);

        $page->set('data.code', $m[1])
            ->call('request')
            ->assertHasNoErrors()
            ->assertRedirect('/admin/login');

        $this->assertTrue(Hash::check('brand-new-7731', $this->owner->fresh()->password));
        $this->assertSame(0, $this->owner->tokens()->count());
        $this->assertNotNull(PasswordResetCode::first()->used_at);
    }

    public function test_the_panel_recovery_says_the_same_for_an_unknown_number_and_sends_nothing(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(RequestPasswordResetBySms::class)
            ->set('data.phone', '09990000000')
            ->call('request')
            ->assertSet('codeRequested', true)
            ->assertNotified('اگر این شماره در سامانه باشد، کد تأیید برایش پیامک شد.');

        $this->assertSame([], Sms::sent());
        $this->assertSame(0, PasswordResetCode::count());
    }

    public function test_the_panel_recovery_is_rate_limited(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        for ($i = 0; $i < 2; $i++) {
            Livewire::test(RequestPasswordResetBySms::class)
                ->set('data.phone', '09151234567')
                ->call('request');
        }

        Livewire::test(RequestPasswordResetBySms::class)
            ->set('data.phone', '09151234567')
            ->call('request')
            ->assertSet('codeRequested', false)
            ->assertNotified('تعداد درخواست‌ها زیاد شد.');

        $this->assertCount(2, Sms::sent());
    }
}
