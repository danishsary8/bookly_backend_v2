<?php

namespace Tests\Feature\Shopping;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsStaff;
use Tests\TestCase;

class OrderNotificationTest extends TestCase
{
    use ActsAsStaff, RefreshDatabase;

    public function test_order_updates_are_private_and_read_state_follows_the_account(): void
    {
        $customer = Customer::factory()->create();
        $order = Order::factory()->create(['customer_id' => $customer->id]);
        $placed = $order->statusHistory()->create(['status' => OrderStatus::Pending]);
        $event = $order->statusHistory()->create(['status' => OrderStatus::Shipped, 'note' => 'Internal']);
        $other = Order::factory()->create()->statusHistory()->create(['status' => OrderStatus::Paid]);

        $path = '/api/v1/order-notifications';
        $this->getJson($path)->assertUnauthorized();
        $this->asToken($customer->createToken('phone', ['customer'])->plainTextToken);
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $event->id)
            ->assertJsonPath('data.0.read', false)
            ->assertJsonPath('data.1.id', $placed->id)
            ->assertJsonPath('data.1.status', 'pending')
            ->assertJsonMissingPath('data.0.note');
        $this->postJson("$path/{$other->id}/read")->assertNotFound();
        $this->postJson("$path/{$event->id}/read")->assertNoContent();
        $this->postJson("$path/{$event->id}/read")->assertNoContent();

        $this->asToken($customer->createToken('laptop', ['customer'])->plainTextToken);
        $this->getJson($path)->assertJsonPath('data.0.read', true);
        $this->assertSame(1, $customer->notifications()->count());
    }
}
