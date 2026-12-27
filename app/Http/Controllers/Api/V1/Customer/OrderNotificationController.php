<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Models\OrderStatusHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;

class OrderNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $customer = $request->user();
        $events = $this->events($request)->with('order:id,order_number')
            ->latest('created_at')->orderByDesc('id')->limit(30)->get();
        $read = $customer->notifications()->whereIn('id', $events->map(fn ($event) => $this->receiptId($event)))->pluck('id')->flip();

        return response()->json(['data' => $events->map(fn ($event) => [
            'id' => $event->id,
            'order_id' => $event->order_id,
            'order_number' => $event->order->order_number,
            'status' => $event->status->value,
            'created_at' => $event->created_at->toISOString(),
            'read' => $read->has($this->receiptId($event)),
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function markRead(Request $request, int $event): JsonResponse
    {
        $customer = $request->user();
        $entry = $this->events($request)->findOrFail($event);
        $customer->notifications()->firstOrCreate(['id' => $this->receiptId($entry)], [
            'type' => 'storefront_order_read',
            'data' => ['event_id' => $entry->id],
            'read_at' => now(),
        ]);

        return response()->json(null, 204);
    }

    private function events(Request $request): Builder
    {
        return OrderStatusHistory::query()
            ->whereHas('order', fn ($order) => $order->where('customer_id', $request->user()->id))
            ->whereIn('status', ['pending', 'paid', 'processing', 'shipped', 'delivered', 'cancelled', 'returned'])
            ->where('created_at', '>=', now()->subDays(60));
    }

    private function receiptId(OrderStatusHistory $event): string
    {
        return (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'bookly:storefront-order-read:'.$event->id);
    }
}
