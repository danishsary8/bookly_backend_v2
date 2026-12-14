<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureCustomerEmailIsVerified;
use App\Http\Middleware\EnsureNotDemoAccount;
use App\Http\Middleware\EnsureShopFeature;
use App\Http\Middleware\EnsureStaffTwoFactorEnabled;
use App\Http\Middleware\RejectImpossibleIds;
use App\Http\Middleware\RunDueMaintenance;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetAppLocaleFromHeader;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->throttleApi('api');
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureShopFeature::class);

        // There is no "login" page to redirect guests to: API requests get a JSON 401 instead, even from a browser tab.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');

        // The free host has no scheduler: the housekeeping jobs run from API traffic (needs RUN_MAINTENANCE_ON_REQUEST=true).
        $middleware->api(append: [RunDueMaintenance::class, SetAppLocaleFromHeader::class]);
        // Before route-model binding looks the id up, or Postgres answers "out of range" with a 500.
        $middleware->api(prepend: [RejectImpossibleIds::class]);
        $middleware->prependToPriorityList(SubstituteBindings::class, RejectImpossibleIds::class);

        // No browser logins or forms here (the API uses Bearer tokens), so web pages such as /docs need no
        // session: visiting them must not write a sessions row or depend on the database.
        $middleware->web(remove: [StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);

        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'verified.customer' => EnsureCustomerEmailIsVerified::class,
            'staff.2fa' => EnsureStaffTwoFactorEnabled::class,
            'not.demo' => EnsureNotDemoAccount::class,
            'shop.feature' => EnsureShopFeature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Reports unhandled errors to Sentry when SENTRY_LARAVEL_DSN is set (does nothing otherwise).
        // Laravel already skips 4xx exceptions such as validation, 401, 403 and 404.
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A missing record answers a plain 404 instead of "No query results for model [App\Models\Order] 7", which
        // would reveal internal class names. Unknown routes keep Laravel's own 404 message.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($e->getPrevious() instanceof ModelNotFoundException && ($request->is('api/*') || $request->expectsJson())) {
                return response()->json(['message' => __('Not found.')], 404);
            }
        });

        // An email that couldn't be sent (mail provider down or refusing) is still reported above,
        // but the customer gets a plain "try again" instead of a 500.
        $exceptions->render(function (TransportExceptionInterface $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => __('messages.email_send_failed'),
                ], 503);
            }
        });
    })->create();
