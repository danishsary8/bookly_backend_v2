<?php

namespace App\Providers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\StaffUser;
use App\Services\AI\EmbeddingClient;
use App\Services\AI\FakeEmbeddingClient;
use App\Services\AI\GeminiEmbeddingClient;
use App\Services\Assistant\AssistantEngine;
use App\Services\Assistant\RulesEngine;
use App\Services\CurrencyService;
use App\Services\KhrRateHistory;
use App\Services\Telegram\TelegramBot;
use App\Support\DashboardCache;
use Database\Seeders\DemoSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AssistantEngine::class, RulesEngine::class);

        // Embeddings client: use fake client in test environment or when configured
        $this->app->bind(EmbeddingClient::class, function ($app) {
            if ($app->environment('testing')) {
                return new FakeEmbeddingClient;
            }

            return new GeminiEmbeddingClient;
        });

        // One instance per request so the exchange rate is read once, not per book.
        $this->app->scoped(CurrencyService::class);
        $this->app->scoped(KhrRateHistory::class);
        // The leaked-password check (PasswordRules) waits at most 5 seconds for Have I Been Pwned, not Laravel's 30.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new NotPwnedVerifier($app[HttpFactory::class], 5));
    }

    public function boot(): void
    {
        Sanctum::authenticateAccessTokensUsing(static function (PersonalAccessToken $token, bool $valid): bool {
            if (! $valid || ! ($staff = $token->tokenable) instanceof StaffUser) {
                return $valid;
            }

            return $staff->is_active
                && $token->created_at->gt(now()->subHours($staff->sessionHours()))
                && ($token->last_used_at ?? $token->created_at)->gt(now()->subMinutes(StaffUser::IDLE_MINUTES));
        });

        // Staff dashboard polls must not extend an unattended session.
        Event::listen(TokenAuthenticated::class, static function (TokenAuthenticated $event): void {
            if (! $event->token->tokenable instanceof StaffUser) {
                $event->token->forceFill(['last_used_at' => now()])->save();
            }
        });

        // Dashboard KPIs: any change on the order side makes the next refresh read fresh numbers (owner 2026-11-26).
        foreach ([Order::class, OrderItem::class, OrderStatusHistory::class, Payment::class, OrderReturn::class] as $model) {
            $model::saved(fn () => DashboardCache::bump());
            $model::deleted(fn () => DashboardCache::bump());
        }

        // Real visitor IP + HTTPS detection behind the host's load balancer (config/app.php, TRUSTED_PROXIES).
        $proxies = trim((string) config('app.trusted_proxies'));
        TrustProxies::at($proxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $proxies)))));

        // Every API route: 120 requests per minute per logged-in user, or per IP for guests. Telegram's own calls to the
        // bot webhook (with the right secret header) are not limited: many customers tapping the bot at once must not
        // make Telegram retry. Calls without the secret are limited like any other request (owner, 2026-10-13).
        RateLimiter::for('api', function (Request $request) {
            if ($request->is('api/v1/telegram/webhook') && TelegramBot::enabled()
                && hash_equals(app(TelegramBot::class)->webhookSecret(), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by($request->user() ? class_basename($request->user()).':'.$request->user()->getKey() : 'ip:'.$request->ip());
        });

        // Login, OTP and reset endpoints: 5 attempts per minute per email (or user) + IP,
        // plus 30 per minute per IP so rotating through many emails does not bypass the limit,
        // plus 20 per hour per email across any IP to block distributed credential-stuffing.
        RateLimiter::for('auth', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));
            $who = $email ?: ($request->user()?->getKey() ?? 'guest');

            $limits = [
                Limit::perMinute(5)->by($who.'|'.$request->ip()),
                Limit::perMinute(30)->by('ip|'.$request->ip()),
            ];

            // The shared demo account (published on /docs) skips the per-email cap, or one busy hour would lock every
            // visitor out; the per-IP limits above still apply to it.
            if ($email !== '' && $email !== DemoSeeder::EMAIL) {
                $limits[] = Limit::perHour(20)->by('email|'.$email);
            }

            return $limits;
        });

        // Sending new codes: 3 per 10 minutes per (target, IP), 10 per 10 minutes per IP, and 5 per hour per email.
        RateLimiter::for('otp-send', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));
            $who = $email ?: ($request->user()?->getKey() ?? 'guest');

            $limits = [
                Limit::perMinutes(10, 3)->by('otp|'.$who.'|'.$request->ip()),
                Limit::perMinutes(10, 10)->by('otp-ip|'.$request->ip()),
            ];

            if ($email !== '' && $email !== DemoSeeder::EMAIL) {
                $limits[] = Limit::perHour(5)->by('otp-email|'.$email);
            }

            return $limits;
        });

        // New Telegram bot links: free to make, but each one is a cache entry. 10 per 10 minutes is plenty.
        // The docs page's demo sign-in: enough for a visitor exploring the API, not enough to farm tokens.
        RateLimiter::for('demo-token', fn (Request $request) => Limit::perHour(10)->by('demo-token|'.$request->ip()));

        RateLimiter::for('telegram-link', fn (Request $request) => Limit::perMinutes(10, 10)
            ->by('telegram|'.($request->user()?->getKey() ?? 'guest').'|'.$request->ip()));

        // Sign-in codes by Telegram (owner's limits, 2026-10-31). Per number (1 a minute, 5 an hour) is counted in
        // PhoneCodeController; these cap one device or network, and code guesses (5 wrong kill a code anyway).
        RateLimiter::for('phone-code-send', fn (Request $request) => Limit::perMinutes(10, 10)->by('phone-code-send|'.$request->ip()));
        RateLimiter::for('phone-code-verify', fn (Request $request) => [
            Limit::perMinute(5)->by('phone-code-verify|'.preg_replace('/\D/', '', (string) $request->input('phone')).'|'.$request->ip()),
            Limit::perMinute(30)->by('phone-code-verify-ip|'.$request->ip()),
        ]);

        // Limits chosen by the owner on 2026-10-13 ("looser" set, docs/RATE_LIMITS.md). Logged-in routes count per
        // customer or staff member, so people sharing a mobile network IP (CGNAT in Cambodia) don't block each other.
        $who = fn (Request $request): string => $request->user() ? class_basename($request->user()).':'.$request->user()->getKey() : 'ip:'.$request->ip();

        // Placing orders holds stock (cash on delivery), so a burst of orders could empty the shelves.
        RateLimiter::for('checkout', fn (Request $request) => [
            Limit::perMinutes(5, 5)->by('checkout-5m|'.$who($request)),
            Limit::perHour(20)->by('checkout-1h|'.$who($request)),
        ]);

        // KHQR payment page (KHQR payments design 3.3): the page asks every 3 seconds (20 a minute; 60 leaves room for
        // several tabs). Its buttons have their own counter, so the polling never uses up Simulate or the riel QR.
        RateLimiter::for('khqr-poll', fn (Request $request) => Limit::perMinute(60)->by('khqr-poll|'.$who($request)));
        RateLimiter::for('khqr-action', fn (Request $request) => Limit::perMinute(10)->by('khqr-action|'.$who($request)));

        // Trying coupon codes. Wrong codes in a row also lock checking for 15 minutes (CouponCheckController).
        RateLimiter::for('coupon-check', fn (Request $request) => Limit::perMinute(10)->by('coupon|'.$who($request)));

        // The website asks every 2 seconds (30 a minute) while the customer is in the bot; 60 leaves room.
        RateLimiter::for('telegram-status', fn (Request $request) => Limit::perMinute(60)
            ->by('telegram-status|'.$request->ip().'|'.substr((string) $request->input('key'), 0, 64)));

        // Public book list: text search costs the database more than browsing.
        RateLimiter::for('support-guest', fn (Request $request) => Limit::perHour(3)->by('support-guest|'.$request->ip()));
        RateLimiter::for('assistant', function (Request $request) {
            $user = $request->user('sanctum');

            return Limit::perMinute(20)->by($user ? 'assistant|'.get_class($user).'|'.$user->getKey() : 'assistant|ip|'.$request->ip());
        });
        RateLimiter::for('support-messages', fn (Request $request) => Limit::perMinute(20)->by('support-write|'.get_class($request->user()).'|'.$request->user()->id));
        // Search-box suggestions fire on every typing pause, so they get more room than full searches.
        RateLimiter::for('suggest', fn (Request $request) => Limit::perMinute(120)->by('suggest|'.$request->ip()));
        RateLimiter::for('catalog', fn (Request $request) => $request->filled('q')
            ? Limit::perMinute(60)->by('catalog-search|'.$request->ip())
            : Limit::perMinute(120)->by('catalog-browse|'.$request->ip()));

        // Dashboard numbers run several aggregate queries each time.
        RateLimiter::for('admin-analytics', fn (Request $request) => Limit::perMinute(30)->by('analytics|'.$who($request)));

        // CSV book import preview and confirm rate limit (10 per hour per admin).
        RateLimiter::for('book-import', fn (Request $request) => Limit::perHour(10)->by('book-import|'.($request->user()?->id ?? $request->ip())));

        // Newsletter sign-up: 5 per hour per IP to prevent inbox flooding.
        RateLimiter::for('newsletter-subscribe', fn (Request $request) => Limit::perHour(5)->by('newsletter-sub|'.$request->ip()));

        // Media uploads for staff: max 30 per minute per staff member.
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(30)->by('uploads|'.$who($request)));
    }
}
