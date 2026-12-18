<?php

namespace App\Http\Controllers\Api\V1\Staff\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\StaffOrderResource;
use App\Models\Order;
use App\Services\Admin\AuditLogger;
use App\Services\Orders\OrderStatusService;
use App\Services\Payments\KhqrPaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== 'waiting' && OrderStatus::tryFrom($value) === null) {
                    $fail('The selected status is invalid.');
                }
            }],
            'payment_method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'q' => ['nullable', 'string', 'max:190'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $term = isset($data['q']) ? '%'.addcslashes($data['q'], '%_').'%' : null;

        return StaffOrderResource::collection(
            Order::query()
                ->with(['customer', 'items.variant.book' => fn ($q) => $q->withTrashed(), 'payments', 'coupon'])
                ->when($data['status'] ?? null, function ($q, $status) {
                    if ($status === 'waiting') {
                        $q->where('is_waiting_stock', true);
                    } else {
                        $q->where('status', $status);
                    }
                })
                ->when($data['payment_method'] ?? null, fn ($q, $method) => $q->where('payment_method', $method))
                ->when($term, fn ($q) => $q->where(fn ($w) => $w
                    ->where('order_number', 'ilike', $term)
                    ->orWhereHas('customer', fn ($c) => $c->withTrashed()->where('email', 'ilike', $term)->orWhere('name', 'ilike', $term))))
                ->when($data['from'] ?? null, fn ($q, $from) => $q->where('placed_at', '>=', $from))
                ->when($data['to'] ?? null, fn ($q, $to) => $q->where('placed_at', '<', Carbon::parse($to)->addDay()))
                ->latest('placed_at')
                ->orderByDesc('id')
                ->paginate($data['per_page'] ?? 20)
                ->withQueryString()
        );
    }

    public function show(int $order): StaffOrderResource
    {
        return new StaffOrderResource($this->find($order));
    }

    public function updateStatus(Request $request, int $order, OrderStatusService $statuses): StaffOrderResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(OrderStatus::class)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $statuses->changeByStaff($this->find($order), OrderStatus::from($data['status']), $request->user(), $data['note'] ?? null);

        return new StaffOrderResource($this->find($order));
    }

    /** An admin confirms a KHQR payment seen elsewhere (e.g. the bank app). Note required; audit log via the status change. */
    public function markPaid(Request $request, int $order, KhqrPaymentService $payments): StaffOrderResource
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500'], 'payment_id' => ['sometimes', 'integer', 'min:1']]);
        $payments->markPaidByStaff($this->find($order), $request->user(), trim($data['note']), $data['payment_id'] ?? null);

        return new StaffOrderResource($this->find($order));
    }

    public function updateStaffNote(Request $request, int $order, AuditLogger $audit): StaffOrderResource
    {
        $data = $request->validate([
            'staff_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $orderModel = $this->find($order);
        $before = $orderModel->getAttributes();
        $staffNote = isset($data['staff_note']) ? trim((string) $data['staff_note']) : null;
        if ($staffNote === '') {
            $staffNote = null;
        }

        $orderModel->update(['staff_note' => $staffNote]);
        $audit->updated($request->user(), $orderModel, $before);

        return new StaffOrderResource($this->find($order));
    }

    private function find(int $order): Order
    {
        return Order::with([
            'customer', 'items.variant.book' => fn ($q) => $q->withTrashed(),
            'payments', 'coupon', 'statusHistory.changedBy',
        ])->findOrFail($order);
    }
}
