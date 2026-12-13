<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A route id with more digits than any database id (bigint, the same as PHP_INT_MAX) can't name a record,
 * so it is not found. Without this, `whereNumber` routes let it through and the int argument or
 * Postgres ("value out of range") turns a bot's guess into a 500.
 */
class RejectImpossibleIds
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->route()?->parameters() ?? [] as $value) {
            if (is_string($value) && ctype_digit($value) && ! self::fits($value)) {
                abort(404);
            }
        }

        return $next($request);
    }

    private static function fits(string $digits): bool
    {
        $digits = ltrim($digits, '0');
        $max = (string) PHP_INT_MAX;

        return strlen($digits) < strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) <= 0);
    }
}
