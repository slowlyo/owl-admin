<?php

namespace Slowlyo\OwlAdmin\Tests\Unit;

use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Slowlyo\OwlAdmin\Models\AdminUser;
use Slowlyo\OwlAdmin\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Slowlyo\OwlAdmin\Support\Cores\Database;
use Illuminate\Testing\TestResponse;

/**
 * 登录失败限流测试。
 *
 * 本用例经完整登录路由做 HTTP 请求, 因 phpunit.xml 只配置了 Unit 测试集,
 * 放在 tests/Unit 下以复用既有 Testbench TestCase 的最小应用环境
 * (内存 sqlite 连接已在基类 defineEnvironment 中配好)。运行: composer test。
 */
class LoginThrottleTest extends TestCase
{
    /**
     * 初始化测试环境。
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // 计数与验证码缓存使用进程内 array store, 避免依赖宿主的缓存表/Redis;
        // 同时刷新已解析的 RateLimiter 单例, 使其改用 array store。
        config()->set('cache.default', 'array');
        $this->app['cache']->purge();
        $this->app->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        \Illuminate\Support\Facades\RateLimiter::clearResolvedInstances();

        config()->set('admin.auth.login_captcha', false);
        config()->set('admin.auth.login_throttle', true);
        config()->set('admin.auth.login_max_attempts', 3);
        config()->set('admin.auth.login_account_max_attempts', 20);
        config()->set('admin.auth.login_lockout_minutes', 15);

        Database::make()->up();

        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * 清理测试环境。
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow(null);

        Database::make()->down();

        parent::tearDown();
    }

    /**
     * 密码连错达到 IP 维度阈值后, 即使密码正确也被锁定拒绝。
     */
    public function test_login_is_locked_after_max_failed_attempts_even_with_correct_password(): void
    {
        $this->createAdminUser('admin', 'correct-password');

        for ($i = 0; $i < 3; $i++) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'admin',
                'password' => 'wrong-password',
            ]));
        }

        $response = $this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]);

        $this->assertLoginThrottled($response);
        $this->assertEmpty($response->json('data.token'));
    }

    /**
     * 登录成功会清零两个维度的失败计数。
     */
    public function test_successful_login_clears_failed_attempts(): void
    {
        $this->createAdminUser('admin', 'correct-password');

        for ($i = 0; $i < 2; $i++) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'admin',
                'password' => 'wrong-password',
            ]));
        }

        $this->assertLoginSuccessful($this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]));

        // 清零后重新计数: 再连错两次仍可成功登录, 不会累计到阈值 3。
        for ($i = 0; $i < 2; $i++) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'admin',
                'password' => 'wrong-password',
            ]));
        }

        $this->assertLoginSuccessful($this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]));
    }

    /**
     * 同一账号从不同 IP 的失败会累计到账号(不限 IP)维度并触发锁定。
     */
    public function test_account_dimension_locks_across_different_ips(): void
    {
        config()->set('admin.auth.login_max_attempts', 5);
        config()->set('admin.auth.login_account_max_attempts', 3);

        $this->createAdminUser('admin', 'correct-password');

        foreach (['1.1.1.1', '2.2.2.2', '3.3.3.3'] as $ip) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'admin',
                'password' => 'wrong-password',
            ], $ip));
        }

        // 新 IP 的计数为 0, 但账号维度已达阈值。
        $this->assertLoginThrottled($this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ], '4.4.4.4'));
    }

    /**
     * 关闭 login_throttle 时恢复旧行为: 不锁定, 正确密码可直接登录。
     */
    public function test_login_throttle_disabled_restores_old_behaviour(): void
    {
        config()->set('admin.auth.login_throttle', false);
        config()->set('admin.auth.login_max_attempts', 2);
        config()->set('admin.auth.login_account_max_attempts', 2);

        $this->createAdminUser('admin', 'correct-password');

        for ($i = 0; $i < 3; $i++) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'admin',
                'password' => 'wrong-password',
            ]));
        }

        $this->assertLoginSuccessful($this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]));
    }

    /**
     * 验证码开启时必填/错误行为不变, 且验证码失败不计入凭据失败计数。
     */
    public function test_captcha_required_and_error_behaviour_unchanged_and_not_counted(): void
    {
        config()->set('admin.auth.login_captcha', true);

        $this->createAdminUser('admin', 'correct-password');

        $missing = $this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]);

        $missing->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('msg', admin_trans('admin.required', ['attribute' => admin_trans('admin.captcha')]));

        for ($i = 0; $i < 3; $i++) {
            $payload = $this->captchaPayload([
                'username' => 'admin',
                'password' => 'correct-password',
            ]);
            $payload['captcha'] = '9999';

            $this->postLogin($payload)
                ->assertOk()
                ->assertJsonPath('status', 1)
                ->assertJsonPath('msg', admin_trans('admin.captcha_error'));
        }

        // 连续验证码错误已达到阈值 3, 若被计数就会被锁定; 正确验证码 + 正确密码应能成功。
        $this->assertLoginSuccessful($this->postLogin($this->captchaPayload([
            'username' => 'admin',
            'password' => 'correct-password',
        ])));
    }

    /**
     * 账号被禁用且密码正确时保持 user_disabled 返回, 且不计数。
     */
    public function test_disabled_user_with_correct_password_is_not_counted(): void
    {
        $this->createAdminUser('disabled', 'correct-password', 0);

        for ($i = 0; $i < 4; $i++) {
            $this->postLogin([
                'username' => 'disabled',
                'password' => 'correct-password',
            ])
                ->assertOk()
                ->assertJsonPath('status', 1)
                ->assertJsonPath('msg', admin_trans('admin.user_disabled'));
        }
    }

    /**
     * 用户名不存在也计入凭据失败, 达到阈值后返回统一的限流文案。
     */
    public function test_unknown_username_counts_towards_throttle(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'ghost',
                'password' => 'wrong-password',
            ]));
        }

        $this->assertLoginThrottled($this->postLogin([
            'username' => 'ghost',
            'password' => 'wrong-password',
        ]));
    }

    /**
     * 锁定期间限流检查优先于验证码校验, 不消耗验证码缓存。
     */
    public function test_locked_login_does_not_consume_captcha(): void
    {
        config()->set('admin.auth.login_captcha', true);
        config()->set('admin.auth.login_max_attempts', 2);

        $this->createAdminUser('admin', 'correct-password');

        for ($i = 0; $i < 2; $i++) {
            $this->assertLoginFailed($this->postLogin($this->captchaPayload([
                'username' => 'admin',
                'password' => 'wrong-password',
            ])));
        }

        $payload = $this->captchaPayload([
            'username' => 'admin',
            'password' => 'correct-password',
        ]);

        $this->assertLoginThrottled($this->postLogin($payload));
        $this->assertSame('1234', cache()->get('captcha:test'));
    }

    /**
     * 锁定窗口过期后可重新登录(时间平移, 不依赖真实等待)。
     */
    public function test_login_lockout_expires_after_lockout_window(): void
    {
        $this->createAdminUser('admin', 'correct-password');

        for ($i = 0; $i < 3; $i++) {
            $this->assertLoginFailed($this->postLogin([
                'username' => 'admin',
                'password' => 'wrong-password',
            ]));
        }

        $this->assertLoginThrottled($this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]));

        Carbon::setTestNow(Carbon::now()->addMinutes(16));

        $this->assertLoginSuccessful($this->postLogin([
            'username' => 'admin',
            'password' => 'correct-password',
        ]));
    }

    protected function createAdminUser(string $username, string $password, int $enabled = 1): AdminUser
    {
        return AdminUser::query()->create([
            'username' => $username,
            'password' => Hash::make($password),
            'enabled' => $enabled,
            'name' => $username,
        ]);
    }

    protected function postLogin(array $payload, ?string $ip = null): TestResponse
    {
        if ($ip !== null) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        }

        return $this->postJson('/' . trim((string) config('admin.route.prefix'), '/') . '/login', $payload);
    }

    protected function captchaPayload(array $payload, string $code = '1234'): array
    {
        cache()->put('captcha:test', $code, 600);

        return array_merge($payload, [
            'sys_captcha' => 'captcha:test',
            'captcha' => $code,
        ]);
    }

    protected function assertLoginFailed(TestResponse $response): void
    {
        $response->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('msg', admin_trans('admin.login_failed'));
    }

    protected function assertLoginThrottled(TestResponse $response): void
    {
        $response->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('msg', admin_trans('admin.login_throttled'));
    }

    protected function assertLoginSuccessful(TestResponse $response): void
    {
        $response->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('msg', admin_trans('admin.login_successful'));

        $this->assertNotEmpty($response->json('data.token'));
    }
}
