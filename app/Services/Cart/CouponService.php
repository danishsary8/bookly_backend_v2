<?php

namespace App\Services\Cart;

use App\Enums\OrderStatus;
use App\Models\Coupon;
use App\Models\Customer;
use Illuminate\Validation\ValidationException;

class CouponService
{
    public const NEW_YEAR_CODE = 'NEWYEAR27';

    /** The answer for a code that doesn't exist (the only refusal that counts as a guess for the coupon lock), in the customer's language. */
    public static function notFoundMessage(): string
    {
        return __('messages.coupon_not_found');
    }

    public static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * Checks a code for this customer and subtotal. Returns the coupon and the discount in cents,
     * or throws a validation error on `code`. Checkout must call this again before placing the order.
     *
     * @return array{coupon: Coupon, discount_cents: int}
     */
    public function evaluate(Customer $customer, string $code, int $subtotalCents): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['code' => $message]);

        $coupon = Coupon::where('code', self::normalize($code))->first();

        // Someone else's store credit answers exactly like a code that doesn't exist (no hint that it does).
        if ($coupon === null || ($coupon->customer_id !== null && $coupon->customer_id !== $customer->id)) {
            $fail(self::notFoundMessage());
        }

        if ($reason = $coupon->unusableReason(number_format($subtotalCents / 100, 2, '.', ''))) {
            $fail($reason);
        }

        // One use per customer; a cancelled order gives the use back.
        $alreadyUsed = $coupon->orders()
            ->where('customer_id', $customer->id)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->exists();

        if ($alreadyUsed) {
            $fail(__('messages.coupon_already_used'));
        }

        if ($coupon->code === self::NEW_YEAR_CODE && $customer->orders()->withTrashed()
            ->where('status', '!=', OrderStatus::Cancelled->value)->exists()) {
            $fail(__('messages.coupon_first_order'));
        }

        return ['coupon' => $coupon, 'discount_cents' => $coupon->discountCentsFor($subtotalCents)];
    }
}
