<?php

namespace Tests\Feature\Auth;

use App\Enums\VerificationPurpose;
use App\Models\Customer;
use App\Models\StaffUser;
use App\Notifications\AccountSecurityNotice;
use App\Notifications\OtpCodeNotification;
use App\Services\Auth\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class StaffAuthTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();

        // Stand-ins for staff and admin feature routes, using the real middleware stacks.
        Route::middleware(['api', 'auth:sanctum', 'abilities:staff', 'staff.2fa'])
            ->get('/api/v1/__test/staff', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'auth:sanctum', 'abilities:staff,admin', 'staff.2fa'])
            ->get('/api/v1/__test/admin', fn () => response()->json(['ok' => true]));
    }

    private function code(string $secret = self::SECRET): string
    {
        return app(TotpService::class)->codeAt($secret, now()->getTimestamp());
    }

    public function test_staff_without_2fa_gets_a_token_that_only_works_for_2fa_setup(): void
    {
        StaffUser::factory()->create(['email' => 'staff@shop.test', 'password_hash' => 'secret123']);

        $response = $this->postJson('/api/v1/staff/auth/login', ['email' => 'staff@shop.test', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('two_factor_setup_required', true);
        $token = $response->json('token');

        $this->withToken($token)->getJson('/api/v1/__test/staff')
            ->assertForbidden()->assertJsonPath('two_factor_setup_required', true);
        $this->withToken($token)->getJson('/api/v1/staff/auth/me')->assertOk();
    }

    public function test_full_2fa_setup_then_challenge_login(): void
    {
        $staff = StaffUser::factory()->create(['email' => 'staff@shop.test', 'password_hash' => 'secret123']);
        $setupToken = $staff->createToken('t', $staff->tokenAbilities())->plainTextToken;

        $secret = $this->withToken($setupToken)->postJson('/api/v1/staff/auth/two-factor/setup')
            ->assertOk()->assertJsonStructure(['secret', 'otpauth_uri'])->json('secret');
        $this->assertStringStartsWith('otpauth://totp/', $this->withToken($setupToken)->postJson('/api/v1/staff/auth/two-factor/setup')->json('otpauth_uri'));
        $secret = $staff->fresh()->two_factor_secret; // second setup call replaced the secret

        $this->withToken($setupToken)->postJson('/api/v1/staff/auth/two-factor/confirm', ['code' => '000000'])->assertUnprocessable();
        $this->withToken($setupToken)->postJson('/api/v1/staff/auth/two-factor/confirm', ['code' => $this->code($secret)])->assertOk();
        $this->assertTrue($staff->fresh()->two_factor_enabled);

        // Now login needs the app code.
        $challenge = $this->postJson('/api/v1/staff/auth/login', ['email' => 'staff@shop.test', 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('token')->json('challenge_token');

        $this->travel(31)->seconds(); // next TOTP window so the confirm code is not counted as a replay
        $token = $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->code($secret)])
            ->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/v1/__test/staff')->assertOk();
    }

    public function test_challenge_rejects_wrong_code_reused_code_and_expired_challenge(): void
    {
        StaffUser::factory()->withTwoFactor(self::SECRET)->create(['email' => 's@shop.test', 'password_hash' => 'secret123']);
        $login = fn () => $this->postJson('/api/v1/staff/auth/login', ['email' => 's@shop.test', 'password' => 'secret123'])->json('challenge_token');

        $challenge = $login();
        $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => '000000'])->assertUnprocessable();

        $code = $this->code();
        $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $code])->assertOk();
        // Challenge is single use, and the same app code cannot be replayed with a new challenge.
        $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $code])->assertUnauthorized();
        $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $login(), 'code' => $code])->assertUnprocessable();

        $old = $login();
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $old, 'code' => $this->code()])->assertUnauthorized();
    }

    public function test_wrong_2fa_codes_are_limited_per_account_not_per_ip(): void
    {
        StaffUser::factory()->withTwoFactor(self::SECRET)->create(['email' => 's@shop.test', 'password_hash' => 'secret123']);
        $wrong = $this->code() === '000000' ? '111111' : '000000';

        // A new IP and a new challenge for every guess: only the per-account count can stop this.
        $attempt = function (int $ip, string $code) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$ip}"]);
            $challenge = $this->postJson('/api/v1/staff/auth/login', ['email' => 's@shop.test', 'password' => 'secret123'])->json('challenge_token');

            return $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $code]);
        };

        for ($i = 1; $i <= 5; $i++) {
            $attempt($i, $wrong)->assertUnprocessable();
        }
        $attempt(50, $this->code())->assertTooManyRequests()->assertHeader('Retry-After');

        $this->travel(16)->minutes();
        $attempt(51, $this->code())->assertOk()->assertJsonStructure(['token']);
    }

    public function test_2fa_attempt_is_counted_before_code_verification(): void
    {
        $staff = StaffUser::factory()->withTwoFactor(self::SECRET)->create(['email' => 's@shop.test', 'password_hash' => 'secret123']);
        $challenge = $this->postJson('/api/v1/staff/auth/login', ['email' => 's@shop.test', 'password' => 'secret123'])->json('challenge_token');

        $limiter = "staff-2fa-wrong:{$staff->id}";
        $attemptsDuringVerification = null;

        $totpMock = $this->partialMock(TotpService::class);
        $totpMock->shouldReceive('verify')->andReturnUsing(function () use ($limiter, &$attemptsDuringVerification) {
            $attemptsDuringVerification = RateLimiter::attempts($limiter);

            return false;
        });

        $this->postJson('/api/v1/staff/auth/two-factor/challenge', [
            'challenge_token' => $challenge,
            'code' => '123456',
        ])->assertUnprocessable();

        $this->assertSame(1, $attemptsDuringVerification, 'Attempt count must be incremented before verifying the code to prevent race conditions.');
    }

    public function test_staff_tokens_expire_after_eight_hours(): void
    {
        $this->freezeSecond(); // the expiry is compared to the second; a slow run must not tick past it
        StaffUser::factory()->withTwoFactor(self::SECRET)->create(['email' => 's@shop.test', 'password_hash' => 'secret123']);
        $challenge = $this->postJson('/api/v1/staff/auth/login', ['email' => 's@shop.test', 'password' => 'secret123'])->json('challenge_token');

        $response = $this->postJson('/api/v1/staff/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->code()])->assertOk();
        $this->assertSame(now()->addHours(8)->toIso8601String(), $response->json('expires_at'));

        $this->travel(29)->minutes();
        $this->withToken($response->json('token'))->getJson('/api/v1/__test/staff')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->travel(1)->minute();
        $this->withToken($response->json('token'))->getJson('/api/v1/__test/staff')->assertUnauthorized();
    }

    public function test_admin_sessions_have_a_four_hour_limit_even_with_recent_activity(): void
    {
        $this->freezeSecond();
        StaffUser::factory()->admin()->create(['email' => 'admin@shop.test', 'password_hash' => 'secret123']);
        $response = $this->postJson('/api/v1/staff/auth/login', ['email' => 'admin@shop.test', 'password' => 'secret123'])->assertOk();
        $this->assertSame(now()->addHours(4)->toIso8601String(), $response->json('expires_at'));
        $this->travel(239)->minutes();
        StaffUser::firstOrFail()->tokens()->update(['last_used_at' => now()]);
        $this->withToken($response->json('token'))->getJson('/api/v1/staff/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->travel(1)->minute();
        $this->withToken($response->json('token'))->getJson('/api/v1/staff/auth/me')->assertUnauthorized();
    }

    public function test_staff_activity_extends_idle_window_but_expired_sessions_cannot_resume(): void
    {
        $staff = StaffUser::factory()->withTwoFactor()->create();
        $token = $staff->createToken('device', $staff->tokenAbilities())->plainTextToken;
        $this->travel(25)->minutes();
        $this->withToken($token)->postJson('/api/v1/staff/auth/activity')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->travel(20)->minutes();
        $this->withToken($token)->getJson('/api/v1/__test/staff')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->travel(10)->minutes();
        $this->withToken($token)->postJson('/api/v1/staff/auth/activity')->assertUnauthorized();
    }

    public function test_old_long_lived_staff_tokens_obey_the_new_cap_and_idle_sessions_are_hidden(): void
    {
        config(['auth.staff_token_hours' => 12]);
        $staff = StaffUser::factory()->withTwoFactor()->create();
        $legacy = $staff->createToken('old', $staff->tokenAbilities(), now()->addHours(12));
        $this->travel(8)->hours();
        $legacy->accessToken->forceFill(['last_used_at' => now()])->save();
        $this->withToken($legacy->plainTextToken)->getJson('/api/v1/__test/staff')->assertUnauthorized();

        $staff->createToken('idle', $staff->tokenAbilities());
        $this->travel(31)->minutes();
        $current = $staff->createToken('current', $staff->tokenAbilities());
        $this->app['auth']->forgetGuards();
        $this->withToken($current->plainTextToken)->getJson('/api/v1/staff/sessions')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.device', 'current');
    }

    public function test_admin_only_routes_reject_regular_staff(): void
    {
        $staff = StaffUser::factory()->withTwoFactor()->create();
        $admin = StaffUser::factory()->admin()->withTwoFactor()->create();

        $this->withToken($staff->createToken('t', $staff->tokenAbilities())->plainTextToken)
            ->getJson('/api/v1/__test/admin')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('t', $admin->tokenAbilities())->plainTextToken)
            ->getJson('/api/v1/__test/admin')->assertOk();
    }

    public function test_customer_token_cannot_reach_staff_routes(): void
    {
        $token = Customer::factory()->create()->createToken('t', ['customer'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/staff/auth/me')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/__test/staff')->assertForbidden();
    }

    public function test_wrong_password_is_401(): void
    {
        StaffUser::factory()->create(['email' => 's@shop.test', 'password_hash' => 'secret123']);

        $this->postJson('/api/v1/staff/auth/login', ['email' => 's@shop.test', 'password' => 'nope12345'])->assertUnauthorized();
    }

    public function test_staff_password_reset_keeps_2fa_enabled(): void
    {
        Notification::fake();
        $staff = StaffUser::factory()->withTwoFactor()->create(['email' => 's@shop.test']);

        $this->postJson('/api/v1/staff/auth/forgot-password', ['email' => 's@shop.test'])->assertOk();
        $code = null;
        Notification::assertSentTo($staff, OtpCodeNotification::class, function ($n) use (&$code) {
            $code = $n->code;

            return $n->purpose === VerificationPurpose::PasswordReset;
        });

        $this->postJson('/api/v1/staff/auth/reset-password', [
            'email' => 's@shop.test', 'code' => $code, 'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertOk();

        $this->assertTrue(Hash::check('newpass123', $staff->fresh()->password_hash));
        $this->assertTrue($staff->fresh()->two_factor_enabled);
    }

    public function test_staff_password_reset_sends_security_notice(): void
    {
        Notification::fake();
        $staff = StaffUser::factory()->withTwoFactor()->create(['email' => 's@shop.test']);

        $this->postJson('/api/v1/staff/auth/forgot-password', ['email' => 's@shop.test'])->assertOk();
        $code = null;
        Notification::assertSentTo($staff, OtpCodeNotification::class, function ($n) use (&$code) {
            $code = $n->code;

            return $n->purpose === VerificationPurpose::PasswordReset;
        });

        $this->postJson('/api/v1/staff/auth/reset-password', [
            'email' => 's@shop.test', 'code' => $code, 'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertOk();

        Notification::assertSentTo($staff, AccountSecurityNotice::class, function ($n) {
            return str_contains($n->subject, 'Your Bookly staff password was reset');
        });
    }

    public function test_staff_login_is_rate_limited_per_email_across_different_ips(): void
    {
        StaffUser::factory()->create(['email' => 'staff_target@shop.test', 'password_hash' => 'correct-pass123']);

        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/v1/staff/auth/login', ['email' => 'staff_target@shop.test', 'password' => 'wrong-pass1'])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.21'])
            ->postJson('/api/v1/staff/auth/login', ['email' => 'staff_target@shop.test', 'password' => 'correct-pass123'])
            ->assertTooManyRequests();
    }
}
