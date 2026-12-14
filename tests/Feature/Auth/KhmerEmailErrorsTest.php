<?php

namespace Tests\Feature\Auth;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Email-related customer errors follow the customer's language, like the rest of the API. */
class KhmerEmailErrorsTest extends TestCase
{
    use RefreshDatabase;

    private array $km = ['Accept-Language' => 'km'];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_no_email_errors_are_in_khmer(): void
    {
        $customer = Customer::factory()->create(['email' => null, 'phone' => '+85512345678']);
        $this->withToken($customer->createToken('t', ['customer'])->plainTextToken);
        $expected = __('messages.account_no_email', [], 'km');

        $this->postJson('/api/v1/auth/verify-email', ['code' => '123456'], $this->km)
            ->assertUnprocessable()->assertJsonPath('message', $expected);
        $this->postJson('/api/v1/auth/resend-verification', [], $this->km)
            ->assertUnprocessable()->assertJsonPath('errors.email.0', $expected);
    }

    public function test_email_code_limit_is_in_khmer(): void
    {
        $customer = Customer::factory()->create(['password_hash' => 'reading123']);
        $token = $customer->createToken('t', ['customer'])->plainTextToken;
        for ($i = 1; $i <= 5; $i++) {
            $this->withToken($token)->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->postJson('/api/v1/me/email', ['email' => "try{$i}@example.com", 'password' => 'reading123'])->assertOk();
        }
        $this->withToken($token)->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->postJson('/api/v1/me/email', ['email' => 'try6@example.com', 'password' => 'reading123'], $this->km)
            ->assertUnprocessable()->assertJsonPath('errors.email.0', __('messages.email_code_limit', ['count' => 5, 'minutes' => 60], 'km'));
    }

    public function test_the_new_keys_have_khmer_text(): void
    {
        foreach (['account_no_email', 'email_code_limit', 'email_taken_by_other_account'] as $key) {
            $this->assertNotSame("messages.{$key}", __("messages.{$key}", [], 'km'));
            $this->assertNotSame(__("messages.{$key}", [], 'en'), __("messages.{$key}", [], 'km'));
        }
    }
}
