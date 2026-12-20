<?php

namespace Tests\Feature\Platform;

use Tests\TestCase;

class DeploymentCheckTest extends TestCase
{
    public function test_checks_the_effective_render_settings_without_printing_values(): void
    {
        config([
            'app.env' => 'production', 'app.debug' => false, 'app.trusted_proxies' => 'REMOTE_ADDR',
            'cors.allowed_origins' => ['https://shop.example.org'], 'cors.allowed_origins_patterns' => [],
            'cors.supports_credentials' => false, 'shop.maintenance_on_request' => true,
        ]);
        $command = 'bookly:check-render https://shop.example.org';
        $this->artisan($command)->assertSuccessful();
        foreach ([
            'app.debug' => true, 'app.env' => 'local', 'app.trusted_proxies' => '*',
            'cors.allowed_origins' => ['https://shop.example.org', '*'],
            'cors.allowed_origins_patterns' => ['~.*~'], 'cors.supports_credentials' => true,
            'shop.maintenance_on_request' => false,
        ] as $key => $value) {
            $old = config($key);
            config([$key => $value]);
            $this->artisan($command)->expectsOutput("REVIEW {$key}")->assertFailed();
            config([$key => $old]);
        }
        $this->artisan('bookly:check-render http://shop.example.org')->assertFailed();
    }
}
