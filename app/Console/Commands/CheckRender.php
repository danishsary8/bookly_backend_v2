<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CheckRender extends Command
{
    protected $signature = 'bookly:check-render {origins* : Approved HTTPS storefront origins}';

    protected $description = 'Compare effective settings with the free Render profile without printing values';

    public function handle(): int
    {
        $origins = $this->argument('origins');
        foreach ($origins as $origin) {
            if (! filter_var($origin, FILTER_VALIDATE_URL) || ! preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?$~iD', $origin)) {
                $this->error('Supply HTTPS origins without paths, credentials or trailing slashes.');

                return self::FAILURE;
            }
        }

        $actual = config('cors.allowed_origins', []);
        sort($actual);
        sort($origins);
        $checks = [
            'app.env' => config('app.env') === 'production',
            'app.debug' => config('app.debug') === false,
            'app.trusted_proxies' => config('app.trusted_proxies') === 'REMOTE_ADDR',
            'cors.allowed_origins' => $actual === $origins,
            'cors.allowed_origins_patterns' => config('cors.allowed_origins_patterns') === [],
            'cors.supports_credentials' => config('cors.supports_credentials') === false,
            'shop.maintenance_on_request' => config('shop.maintenance_on_request') === true,
        ];
        foreach ($checks as $key => $passed) {
            $this->line(($passed ? 'OK ' : 'REVIEW ').$key);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
