<?php

namespace App\Services\Telegram\Shop;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Services\Cart\CartService;
use App\Services\Orders\CheckoutService;
use App\Services\Payments\KhqrPaymentService;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Checkout in the Bookly bot: choose a saved address, see the totals, pay. Orders go through the website's
 * CheckoutService (same prices, stock locks, offers and idempotency). Addresses are added on the website only.
 */
class Checkout
{
    /** Addresses offered as buttons; the default one comes first. */
    private const MAX_ADDRESSES = 5;

    public function __construct(private readonly CheckoutService $checkout, private readonly CartService $carts, private readonly CartView $cartView,
        private readonly KhqrPaymentService $khqr) {}

    /** "Checkout": checks the cart, then asks which saved address to deliver to. */
    public function start(ShopChat $chat, Customer $customer): void
    {
        if (! $this->cartIsReady($chat, $customer)) {
            return;
        }
        $addresses = $customer->addresses()->orderByDesc('is_default')->orderBy('id')->limit(self::MAX_ADDRESSES)->get();
        $addAddress = [['text' => $chat->t('new_address'), 'callback_data' => 'newaddr']];
        if ($addresses->isEmpty()) {
            $chat->send($chat->t('no_address'), ['inline_keyboard' => [$addAddress, [['text' => $chat->t('add_address'), 'url' => $this->url('/account/addresses')]]]]);

            return;
        }
        $rows = $addresses->map(fn (CustomerAddress $a) => [['text' => $this->describe($a), 'callback_data' => 'addr:'.$a->id]])->all();
        $chat->send($chat->t('choose_address'), ['inline_keyboard' => [...$rows, $addAddress]]);
    }

    /** An address was chosen: the totals for delivery there, and one button per way to pay. */
    public function address(ShopChat $chat, Customer $customer, int $addressId): void
    {
        if (($address = $this->ownAddress($chat, $customer, $addressId)) === null || ! $this->cartIsReady($chat, $customer)) {
            return;
        }
        $quote = $this->checkout->quote($customer, null, $address->id);
        $khqr = (bool) config('payments.khqr.enabled');

        $lines = [$chat->t('deliver_to', ['address' => $this->describe($address)]), ''];
        $lines[] = $chat->t('line_subtotal', ['amount' => Money::format($quote['subtotal_cents'])]);
        // The KHQR discount only applies when paying by KHQR: the COD figures leave it out.
        $codDiscount = $quote['discount_cents'] - $quote['khqr_discount_cents'];
        if ($codDiscount > 0) {
            $lines[] = $chat->t('line_discount', ['amount' => Money::format($codDiscount)]);
        }
        $lines[] = $quote['shipping_cents'] > 0 ? $chat->t('line_delivery', ['amount' => Money::format($quote['shipping_cents'])]) : $chat->t('line_delivery_free');
        $lines[] = $chat->t('line_total', ['amount' => Money::format($quote['cod_total_cents'])]);
        if (is_array($quote['estimated_delivery'] ?? null)) {
            $etaKey = match ($chat->locale()) {
                'km' => 'delivery_time_km',
                'zh-CN' => 'delivery_time_zh',
                default => 'delivery_time_en',
            };
            $lines[] = $chat->t('line_eta', ['when' => $quote['estimated_delivery'][$etaKey] ?? $quote['estimated_delivery']['delivery_time_en']]);
        }
        if (is_string($quote['shipping_notice'] ?? null)) {
            $lines[] = $quote['shipping_notice'];
        }
        if ($khqr && ($quote['khqr_saving_cents'] ?? 0) > 0) {
            $lines[] = $chat->t('khqr_saving', ['amount' => Money::format($quote['khqr_saving_cents'])]);
        }
        if (! $quote['cod_allowed']) {
            $lines[] = '';
            $lines[] = $chat->t('cod_limit');
        }

        $buttons = [];
        if ($quote['cod_allowed']) {
            $buttons[] = [['text' => $chat->t('pay_cod'), 'callback_data' => 'pay:cod:'.$address->id.':'.$this->due($customer, $address->id, PaymentMethod::Cod)]];
        }
        if ($khqr) {
            $buttons[] = [['text' => $chat->t('pay_khqr'), 'callback_data' => 'pay:khqr:'.$address->id.':'.$this->due($customer, $address->id, PaymentMethod::Khqr)]];
        }
        $buttons[] = [['text' => $chat->t('checkout_on_website'), 'url' => $this->url('/checkout')]];
        $chat->send(implode("\n", $lines), ['inline_keyboard' => $buttons]);
    }

    /**
     * "Pay" on the totals message. The key is the chat and that message, so tapping it again (or Telegram sending the
     * tap twice) finds the order already placed instead of placing a second one.
     *
     * @return ?Order the order placed by this tap, null when nothing new was placed
     */
    public function pay(ShopChat $chat, Customer $customer, PaymentMethod $method, int $addressId, int $messageId, ?int $shownCents): ?Order
    {
        $key = 'tg-'.$chat->id.'-'.$messageId;
        $placed = Order::where('customer_id', $customer->id)->where('idempotency_key', $key)->first();
        if ($placed !== null) {
            $chat->send($chat->t('order_already', ['number' => $placed->order_number]));

            return null;
        }
        if ($this->ownAddress($chat, $customer, $addressId) === null || ! $this->cartIsReady($chat, $customer)) {
            return null;
        }
        // The button carries the total it was shown with: an old totals message (the cart, an offer or the delivery
        // fee changed since) shows the new totals instead of placing an order the shopper never saw priced.
        if ($shownCents !== $this->due($customer, $addressId, $method)) {
            $chat->send($chat->t('cart_changed_since'));
            $this->address($chat, $customer, $addressId);

            return null;
        }

        // An order placed here is followed here: its updates come to this chat.
        $customer->forceFill(['telegram_order_updates' => true])->save();
        try {
            $result = $this->checkout->place($customer, $addressId, null, $key, paymentMethod: $method);
        } catch (ValidationException $e) {
            $chat->send((string) collect($e->errors())->flatten()->first());
            $this->cartView->show($chat, $customer);

            return null;
        }
        if (! $result['created']) {
            $chat->send($chat->t('order_already', ['number' => $result['order']->order_number]));

            return null;
        }
        $order = $result['order'];
        $order->forceFill(['source' => 'telegram'])->save();
        if ($method === PaymentMethod::Khqr) {
            $this->sendQr($chat, $order);
        }

        return $order;
    }

    /** The order's KHQR as a photo to scan with a bank app, with "I've paid" and a link to the order page. */
    public function sendQr(ShopChat $chat, Order $order): void
    {
        $payment = $this->khqr->qr($order, 'USD');
        $caption = $chat->t('khqr_caption', [
            'number' => $order->order_number,
            'amount' => Money::format(Money::toCents((string) $payment->amount)),
            'minutes' => $this->minutesLeft($order),
        ]);
        if (KhqrPaymentService::mode() === 'test') {
            $caption .= "\n\n".$chat->t('khqr_test_mode');
        }
        $markup = ['inline_keyboard' => [
            [['text' => $chat->t('khqr_ive_paid'), 'callback_data' => 'paid:'.$order->id]],
            [['text' => $chat->t('open_order'), 'url' => $this->url('/account/orders/'.$order->id)]],
        ]];
        if ($chat->upload(KhqrImage::png((string) $payment->raw_response['qr']), $caption, $markup) === null) {
            $chat->send($caption, $markup); // the photo could not be sent: the order page shows the same QR
        }
    }

    /** "I've paid": asks for the payment's state. @return ?string the toast */
    public function paid(ShopChat $chat, Customer $customer, int $orderId): ?string
    {
        $order = Order::where('customer_id', $customer->id)->where('payment_method', PaymentMethod::Khqr)->find($orderId);
        if ($order === null) {
            return $chat->t('order_not_found');
        }
        $order = $this->khqr->refresh($order);
        if ($order->status === OrderStatus::Pending) {
            return $chat->t('khqr_not_yet', ['minutes' => $this->minutesLeft($order)]);
        }
        $chat->send($chat->t($order->status === OrderStatus::Cancelled ? 'khqr_expired' : 'khqr_paid', ['number' => $order->order_number]));

        return null;
    }

    /** "Pay with KHQR" in My orders: the QR again while the order waits, else what happened to it. @return ?string the toast */
    public function qrAgain(ShopChat $chat, Customer $customer, int $orderId): ?string
    {
        $order = Order::where('customer_id', $customer->id)->where('payment_method', PaymentMethod::Khqr)->find($orderId);
        if ($order !== null && $this->khqr->refresh($order)->status === OrderStatus::Pending) {
            $this->sendQr($chat, $order->fresh());

            return null;
        }

        return $this->paid($chat, $customer, $orderId);
    }

    /** What this way of paying costs for the cart today (KHQR can be cheaper). */
    private function due(Customer $customer, int $addressId, PaymentMethod $method): int
    {
        return (int) $this->checkout->quote($customer, null, $addressId, paymentMethod: $method)['total_cents'];
    }

    private function minutesLeft(Order $order): int
    {
        return max(1, (int) ceil(now()->diffInSeconds($this->khqr->deadline($order), false) / 60));
    }

    /** Takes the ebook and audiobook lines out of the cart, then shows it. */
    public function removeDigital(ShopChat $chat, Customer $customer): void
    {
        $this->carts->cartFor($customer)->items()->with('variant')->get()
            ->filter(fn (CartItem $item) => $item->variant?->format->isDigital() ?? false)
            ->each(fn (CartItem $item) => $this->carts->remove($customer, $item->id));
        $this->cartView->show($chat, $customer);
    }

    /** False after telling the chat why the cart cannot be checked out here. */
    private function cartIsReady(ShopChat $chat, Customer $customer): bool
    {
        $summary = $this->carts->summary($customer);
        if ($summary['lines']->isEmpty()) {
            $this->cartView->show($chat, $customer);

            return false;
        }
        if ($summary['lines']->contains(fn ($line) => $line['item']->variant->format->isDigital())) {
            $chat->send($chat->t('digital_in_cart'), ['inline_keyboard' => [
                [['text' => $chat->t('remove_digital'), 'callback_data' => 'rmdigital']],
                [['text' => $chat->t('checkout_on_website'), 'url' => $this->url('/checkout')]],
            ]]);

            return false;
        }
        if (! $summary['can_checkout']) {
            $this->cartView->show($chat, $customer); // its lines say what is wrong

            return false;
        }

        return true;
    }

    private function ownAddress(ShopChat $chat, Customer $customer, int $addressId): ?CustomerAddress
    {
        $address = $customer->addresses()->find($addressId);
        if ($address === null) {
            $chat->send($chat->t('address_gone'));
        }

        return $address;
    }

    /** "Home — 12 Street 310, Phnom Penh", short enough for a button. */
    private function describe(CustomerAddress $address): string
    {
        $place = implode(', ', array_filter([$address->address_line1, $address->city]));
        $text = trim(($address->label ?: $address->recipient_name).' — '.$place, ' —');

        return mb_strimwidth($text, 0, 60, '…');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('shop.url'), '/').$path;
    }
}
