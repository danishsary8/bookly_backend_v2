<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A missing record answers a plain 404, never the internal model class name (e.g. App\Models\Order). */
class NotFoundResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_missing_record_does_not_reveal_the_model_class(): void
    {
        config(['app.debug' => false]);

        $this->getJson('/api/v1/books/999999')->assertNotFound()->assertExactJson(['message' => 'Not found.']);

        $customer = Customer::factory()->create();
        $this->withToken($customer->createToken('t', ['customer'])->plainTextToken)
            ->getJson('/api/v1/orders/999999')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_an_unknown_route_still_answers_json_404(): void
    {
        $this->getJson('/api/v1/no-such-route')->assertNotFound()->assertJsonStructure(['message']);
    }

    /** An id bigger than any database id (bots try these) is simply not found, not a server error. */
    public function test_an_id_too_big_to_exist_answers_404_not_500(): void
    {
        foreach (['99999999999999999999', '9223372036854775808'] as $id) {
            $this->getJson("/api/v1/books/{$id}")->assertNotFound();
            $this->getJson("/api/v1/authors/{$id}")->assertNotFound();
        }
        // The largest id that can exist is still looked up normally.
        $this->getJson('/api/v1/books/9223372036854775807')->assertNotFound();

        $customer = Customer::factory()->create();
        $this->withToken($customer->createToken('t', ['customer'])->plainTextToken)
            ->getJson('/api/v1/orders/99999999999999999999')->assertNotFound();
    }
}
