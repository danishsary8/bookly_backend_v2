<?php

namespace App\Models;

use App\Enums\CouponType;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'type', 'value', 'min_order_amount', 'max_uses', 'used_count', 'starts_at', 'expires_at', 'is_active',
        'customer_id', 'earned_by_order_id', 'reward_rule_id', 'max_discount', 'reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => CouponType::class,
            'value' => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'max_uses' => 'integer',
            'used_count' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
            'max_discount' => 'decimal:2',
            'reminded_at' => 'datetime',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** The customer a store credit belongs to; null for a public coupon. */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** Store credit = a coupon locked to one customer (made by a store-credit refund). */
    public function isStoreCredit(): bool
    {
        return $this->customer_id !== null && $this->earned_by_order_id === null;
    }

    /** A reward coupon: earned by an order under a reward rule ("10% off your next order"). */
    public function isReward(): bool
    {
        return $this->earned_by_order_id !== null;
    }

    /** The order that earned this reward coupon. */
    public function earnedBy(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'earned_by_order_id');
    }

    /** Returns null when usable, otherwise the reason it cannot be applied. */
    public function unusableReason(string $subtotal): ?string
    {
        return match (true) {
            ! $this->is_active => __('messages.coupon_inactive'),
            $this->starts_at !== null && $this->starts_at->isFuture() => __('messages.coupon_not_started'),
            $this->expires_at !== null && $this->expires_at->isPast() => __('messages.coupon_expired'),
            $this->max_uses !== null && $this->used_count >= $this->max_uses => __('messages.coupon_used_up'),
            $this->min_order_amount !== null && Money::toCents($subtotal) < Money::toCents($this->min_order_amount) => __('messages.coupon_min_order', ['amount' => $this->min_order_amount]),
            default => null,
        };
    }

    /** Discount in cents for a subtotal in cents, never more than the subtotal. */
    public function discountCentsFor(int $subtotalCents): int
    {
        $discount = $this->type === CouponType::Percentage
            ? intdiv($subtotalCents * Money::toCents($this->value), 10000)
            : Money::toCents($this->value);
        if ($this->max_discount !== null) {
            $discount = min($discount, Money::toCents($this->max_discount)); // reward coupons: "10%, at most $5"
        }

        return min($discount, $subtotalCents);
    }
}
